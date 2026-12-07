<?php

namespace Tests\Feature;

use App\Jobs\InspectMediaProject;
use App\Jobs\ProcessMediaRun;
use App\Models\MediaProject;
use App\Models\MediaRun;
use App\Models\User;
use App\Services\Media\MediaPipeline;
use App\Services\Media\MediaRuntime;
use App\Services\Media\ShortsCaptions;
use App\Services\Media\ShortsPlanner;
use App\Services\Media\ShortsRenderer;
use App\Services\PackageCatalog;
use App\Services\UsageLedger;
use App\Support\MediaSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Shorts Maker: the AI picks moments and writes caption beats, the customer reviews the clips,
 * and every clip is exported as its own vertical MP4 with animated captions and a poster.
 */
class ShortsMakerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        Storage::fake('r2');
        config(['filesystems.media_disk' => 'local', 'media.gemini_key' => 'test-provider-key', 'media.studio_testing' => false]);
        Http::preventStrayRequests();
        if (! app(MediaRuntime::class)->available()) {
            $this->markTestSkipped('FFmpeg is required for Shorts rendering.');
        }
    }

    private function settings(array $extra = []): array
    {
        return MediaSettings::normalize(['workflow' => 'shorts', 'mode' => 'subs', 'output' => 'burn', 'shorts_count' => 2, 'shorts_length' => 'short', 'caption_style' => 'pop', 'shorts_framing' => 'smart', ...$extra]);
    }

    private function project(): MediaProject
    {
        $project = MediaProject::factory()->create(['status' => 'validating', 'metadata' => null, 'storage_disk' => 'local', 'settings' => $this->settings()]);
        Storage::disk('local')->makeDirectory('media/'.$project->id);
        $path = Storage::disk('local')->path($project->source_path);
        app(MediaRuntime::class)->execute('ffmpeg', ['-nostdin', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'testsrc2=size=640x360:rate=24', '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000',
            '-t', '12', '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-threads', '1', $path]);
        clearstatcache(true, $path);
        $project->update(['expected_bytes' => filesize($path), 'uploaded_bytes' => filesize($path)]);
        app()->call([new InspectMediaProject($project->id), 'handle']);

        return $project->fresh();
    }

    private function reply(array $data): array
    {
        return ['steps' => [['type' => 'model_output', 'content' => [['type' => 'text', 'text' => json_encode($data, JSON_UNESCAPED_UNICODE)]]]]];
    }

    private function fakeProvider(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => function (Request $request) {
            $properties = $request['response_format']['schema']['properties'] ?? [];
            if (isset($properties['segments'])) {
                return Http::response($this->reply(['summary' => 'A talk about wonders.', 'segments' => [
                    ['start' => 1.0, 'end' => 4.0, 'source_text' => 'Wonders that challenge our minds.'],
                    ['start' => 4.2, 'end' => 8.0, 'source_text' => 'This creature can change its colour.'],
                    ['start' => 8.2, 'end' => 11.0, 'source_text' => 'Nobody expected that.'],
                ]]));
            }
            if (isset($properties['clips']['items']['properties']['beats'])) {
                return Http::response($this->reply(['clips' => [
                    ['start' => 1.0, 'end' => 11.0, 'title' => 'Wonders {that} shock', 'hook' => 'Surprising fact', 'hook_my' => 'အံ့သြစရာ', 'hook_th' => 'ข้อเท็จจริง', 'score' => 91, 'beats' => [
                        ['start' => 1.0, 'end' => 2.5, 'text' => 'Wonders that', 'highlight' => 'Wonders'],
                        ['start' => 2.5, 'end' => 4.0, 'text' => 'challenge our minds', 'highlight' => 'challenge'],
                        ['start' => 4.2, 'end' => 8.0, 'text' => 'it changes colour', 'highlight' => 'missing'],
                    ]],
                    // Overlaps the first clip, so it is dropped.
                    ['start' => 2.0, 'end' => 9.0, 'title' => 'Overlap', 'score' => 50, 'beats' => []],
                ]]));
            }

            return Http::response($this->reply(['clips' => [['index' => 0, 'focus_x' => 0.3]]]));
        }]);
    }

    public function test_ai_picks_moments_customer_edits_and_each_clip_exports_as_vertical_mp4(): void
    {
        $this->fakeProvider();
        $project = $this->project();
        $run = MediaRun::factory()->for($project, 'project')->create(['settings' => $project->settings, 'lines' => [], 'stages' => []]);
        $project->update(['active_run_id' => $run->id, 'status' => 'queued']);
        $usage = app(UsageLedger::class)->reserve($run);
        (new ProcessMediaRun($run->id))->handle(app(MediaPipeline::class));

        $project->refresh();
        $this->assertSame('awaiting_review', $project->status, (string) $project->error_code);
        $this->assertSame('charged', $usage->fresh()->status);
        $this->assertCount(1, $project->lines);
        $clip = $project->lines[0];
        $this->assertSame([1.0, 11.0, 91, 0.3], [(float) $clip['start'], (float) $clip['end'], $clip['score'], (float) $clip['focus_x']]);
        $this->assertSame('Wonders', $clip['beats'][0]['highlight']);
        $this->assertSame('', $clip['beats'][2]['highlight']);
        Http::assertSentCount(3);
        $this->assertSame(['en' => 'Surprising fact', 'my' => 'အံ့သြစရာ', 'th' => 'ข้อเท็จจริง'], $clip['hooks']);

        $revision = hash('sha256', json_encode($project->lines));
        $this->actingAs($project->user)->patchJson('/media/projects/'.$project->id.'/shorts', ['revision' => $revision, 'clips' => [
            ['scene_id' => $clip['scene_id'], 'start' => 1.0, 'end' => 9.0, 'title' => 'Nature is wild', 'included' => true,
                'beats' => array_map(fn ($beat) => ['text' => $beat['text'], 'highlight' => $beat['highlight']], $clip['beats'])],
        ]])->assertOk()->assertJsonPath('project.lines.0.title', 'Nature is wild');
        $this->patchJson('/media/projects/'.$project->id.'/shorts', ['revision' => $revision, 'clips' => [['scene_id' => $clip['scene_id'], 'start' => 1, 'end' => 9, 'included' => true]]])
            ->assertUnprocessable()->assertJsonValidationErrors('clips');
        $project->refresh();
        $this->assertSame(9.0, (float) $project->lines[0]['end']);
        $this->assertTrue(collect($project->lines[0]['beats'])->every(fn ($beat) => $beat['end'] <= 9.0));

        $run->refresh()->forceFill(['phase' => 'generate', 'status' => 'queued'])->save();
        app(UsageLedger::class)->reserve($run);
        (new ProcessMediaRun($run->id))->handle(app(MediaPipeline::class));
        $project->refresh();
        $this->assertSame('completed', $project->status, (string) $project->error_code);
        $this->assertCount(1, $project->metadata['shorts']);
        $short = $project->metadata['shorts'][0];
        $this->assertSame([1080, 1920], [$short['width'], $short['height']]);
        $this->assertEqualsWithDelta(8.0, $short['duration'], 0.4);
        $this->assertSame($short['path'], $project->output_path);
        Storage::disk('local')->assertExists($short['poster']);
        $this->assertSame(1, $usage->fresh()->charged_videos);

        $this->get('/media/projects/'.$project->id.'/shorts/0/video')->assertOk()->assertHeader('Content-Type', 'video/mp4');
        $this->get('/media/projects/'.$project->id.'/shorts/0/poster')->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->get('/media/projects/'.$project->id.'/shorts/0/video?download=1')->assertOk()->assertDownload('nature-is-wild-1.mp4');
        $this->get('/media/projects/'.$project->id.'/shorts/5/video')->assertNotFound();
        $this->getJson('/media/projects/'.$project->id)->assertOk()->assertJsonPath('project.shorts.0.title', 'Nature is wild');
        $this->actingAs(User::factory()->create())->get('/media/projects/'.$project->id.'/shorts/0/video')->assertNotFound();
    }

    public function test_shorts_settings_are_validated_and_packages_lock_the_workflow_until_enabled(): void
    {
        $project = MediaProject::factory()->create(['status' => 'ready']);
        $this->actingAs($project->user)->patchJson('/media/projects/'.$project->id, ['title' => 'Shorts', 'settings' => [...$this->settings(), 'mode' => 'dub']])
            ->assertUnprocessable()->assertJsonValidationErrors('settings.mode');
        $this->patchJson('/media/projects/'.$project->id, ['title' => 'Shorts', 'settings' => [...$this->settings(), 'caption_style' => 'glitter', 'shorts_count' => 30]])
            ->assertUnprocessable()->assertJsonValidationErrors(['settings.caption_style', 'settings.shorts_count']);
        $this->assertSame('shorts', PackageCatalog::workflowOf($this->settings()));
        $this->assertSame('locked', PackageCatalog::workflows(['features' => ['movie' => true]])['shorts']['access']);
        $this->assertSame('included', PackageCatalog::workflows(['features' => ['shorts' => true]])['shorts']['access']);
    }

    public function test_changing_what_picks_the_moments_asks_to_find_them_again_but_looks_keep_the_clips(): void
    {
        $clip = ['index' => 0, 'start' => 1.0, 'end' => 20.0, 'title' => 'Clip', 'text' => 'Clip', 'included' => true];
        $project = MediaProject::factory()->create(['status' => 'awaiting_review', 'settings' => $this->settings(), 'lines' => [$clip]]);
        $this->actingAs($project->user);
        $save = fn (array $extra, bool $confirm = false) => $this->patchJson('/media/projects/'.$project->id, ['title' => 'Shorts', 'settings' => $this->settings($extra), 'confirm_reanalysis' => $confirm]);

        // Caption looks, logo and music only shape the export: the clips stay.
        $save(['caption_style' => 'karaoke', 'caption_color' => '#22C55E', 'caption_position' => 'lower', 'brand_mark' => 'corner'])->assertOk()->assertJsonCount(1, 'project.lines');
        foreach ([['caption_lang' => 'my'], ['shorts_count' => 3], ['shorts_length' => 'medium'], ['shorts_framing' => 'blur'], ['instructions' => 'funny moments']] as $change) {
            $save($change)->assertConflict()->assertJsonPath('code', 'confirm_reanalysis');
        }
        $this->assertCount(1, $project->fresh()->lines, 'Nothing changes until the customer confirms.');
        $save(['caption_lang' => 'my'], true)->assertOk()->assertJsonCount(0, 'project.lines')->assertJsonPath('project.status', 'ready');
        $this->assertSame('my', $project->fresh()->settings['caption_lang']);
    }

    public function test_captions_are_escaped_styled_and_follow_the_settings(): void
    {
        $captions = app(ShortsCaptions::class);
        $clip = ['start' => 10, 'end' => 16, 'title' => 'Hack {\\fs200}', 'beats' => [['start' => 10.5, 'end' => 12, 'text' => 'big {\\b1} win', 'highlight' => 'win']]];
        $pop = $captions->script($clip, $this->settings(), 1080, 1920);
        $this->assertStringNotContainsString('{\\fs200}', $pop);
        $this->assertStringContainsString('｛＼FS200｝', $pop);
        $this->assertStringContainsString('Style: Cap,Poppins ExtraBold', $pop);
        $this->assertStringContainsString('0:00:00.50,0:00:02.00,Cap', $pop);
        $this->assertStringContainsString('HACK', $pop);
        $karaoke = $captions->script($clip, $this->settings(['caption_style' => 'karaoke', 'caption_title' => false]), 720, 1280);
        $this->assertStringContainsString('\\kf', $karaoke);
        $this->assertStringContainsString('PlayResX: 720', $karaoke);
        $this->assertStringNotContainsString(',Title,', $karaoke);
        $burmese = $captions->script(['start' => 0, 'end' => 3, 'title' => 'အံ့ဩစရာ', 'beats' => [['start' => 0, 'end' => 2, 'text' => 'ဒီ သတ္တဝါ', 'highlight' => '']]], $this->settings(['caption_style' => 'neon']), 1080, 1920);
        $this->assertStringContainsString('Style: Cap,Padauk', $burmese);
        $quiet = $captions->script($clip, $this->settings(['caption_words' => false]), 1080, 1920);
        $this->assertStringNotContainsString(',Cap,', $quiet);
    }

    public function test_library_lists_shorts_as_their_own_type(): void
    {
        $shorts = MediaProject::factory()->create(['status' => 'completed', 'settings' => $this->settings(), 'metadata' => ['duration' => 60, 'width' => 1920, 'height' => 1080, 'audio' => true, 'poster' => true,
            'shorts' => [['title' => 'Clip', 'path' => 'media/x/short-1.mp4', 'poster' => 'media/x/short-1.jpg', 'duration' => 20, 'bytes' => 10, 'width' => 1080, 'height' => 1920]]]]);
        MediaProject::factory()->create(['user_id' => $shorts->user_id, 'status' => 'completed', 'settings' => MediaSettings::normalize(['mode' => 'subs', 'workflow' => 'subtitles'])]);
        $this->actingAs($shorts->user)->get('/projects?mode=shorts')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->has('projects.data', 1)->where('projects.data.0.id', $shorts->id)
            ->where('projects.data.0.shorts.0.poster', '/media/projects/'.$shorts->id.'/shorts/0/poster'));
        $this->get('/projects?mode=subs')->assertInertia(fn (AssertableInertia $page) => $page->has('projects.data', 1)->where('projects.data.0.settings.workflow', 'subtitles'));
    }

    public function test_original_subtitles_are_cut_off_before_framing(): void
    {
        $renderer = app(ShortsRenderer::class);
        $plain = $renderer->graph('smart', 0.4, 1080, 1920, 8, 'a.ass', false);
        $covered = $renderer->graph('smart', 0.4, 1080, 1920, 8, 'a.ass', false, true);
        $this->assertStringNotContainsString('[clean]', $plain);
        $this->assertStringContainsString('[0:v]crop=iw:trunc(ih*0.76/2)*2:0:0[clean]', $covered);
        $this->assertStringNotContainsString('boxblur', $covered);
        $this->assertStringContainsString('[clean]scale=1080:1920', $covered);
        $this->assertFalse(MediaSettings::normalize([])['shorts_cover']);
    }

    public function test_beats_fall_back_to_the_transcript_when_the_ai_beats_are_unusable(): void
    {
        $beats = app(ShortsPlanner::class)->beats([['start' => 'x', 'end' => 2, 'text' => 'bad']], 0, 6, [['start' => 0.5, 'end' => 5.5, 'text' => 'one two three four five six']]);
        $this->assertSame(['one two three', 'four five six'], array_column($beats, 'text'));
        $this->assertEqualsWithDelta(5.5, end($beats)['end'], 0.01);
    }
}
