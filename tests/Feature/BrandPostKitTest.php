<?php

namespace Tests\Feature;

use App\Exceptions\MediaFailure;
use App\Jobs\GeneratePostKit;
use App\Models\BrandKit;
use App\Models\CustomerPackageAssignment;
use App\Models\MediaPostKit;
use App\Models\MediaProject;
use App\Models\MediaRun;
use App\Models\MusicTrack;
use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\User;
use App\Services\Brand\BrandComposer;
use App\Services\Brand\BrandKits;
use App\Services\Brand\BrandPlan;
use App\Services\Brand\MusicLibrary;
use App\Services\Brand\OutroCard;
use App\Services\Brand\PostKits;
use App\Services\Media\GeminiClient;
use App\Services\Media\MediaRenderer;
use App\Services\UsageLedger;
use App\Support\MediaSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Brand Kit (own logo / channel name on exports), outro card, background music and the
 * post captions written after an export. Plan features gate everything on the server.
 */
class BrandPostKitTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['media.studio_testing' => false]);
        $this->customer = User::factory()->create(['is_admin' => false, 'managed_account' => true, 'preferred_locale' => 'my']);
    }

    protected function tearDown(): void
    {
        Storage::disk('local')->deleteDirectory('brand');
        Storage::disk('local')->deleteDirectory('music');
        Storage::disk('local')->deleteDirectory('brand-test');
        parent::tearDown();
    }

    private function logo(int $width = 300, int $height = 120): UploadedFile
    {
        // A red block inside a transparent margin: the margin is trimmed when saved.
        $image = imagecreatetruecolor($width, $height);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledrectangle($image, 50, 20, $width - 51, $height - 21, imagecolorallocatealpha($image, 220, 30, 30, 0));
        $path = tempnam(sys_get_temp_dir(), 'logo').'.png';
        imagepng($image, $path);

        return new UploadedFile($path, 'logo.png', 'image/png', null, true);
    }

    private function assign(array $features): void
    {
        $definition = [...Package::factory()->make()->definition, 'max_video_seconds' => 7200, 'included_minutes' => 1000, 'included_seconds' => 60000];
        $definition['features'] = [...$definition['features'], ...$features];
        $package = Package::factory()->create(['status' => 'active', 'published_version' => 1, 'name' => 'Pro '.uniqid(), 'definition' => $definition]);
        $version = PackageVersion::create(['package_id' => $package->id, 'number' => 1, 'definition' => $definition]);
        CustomerPackageAssignment::create(['user_id' => $this->customer->id, 'package_id' => $package->id, 'package_version_id' => $version->id, 'source' => 'payment_new',
            'snapshot' => ['name' => 'Pro', 'code' => $package->code, 'type' => 'paid', 'version' => 1, 'definition' => $definition], 'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(20)]);
    }

    private function mediaRun(array $settings = [], array $project = []): MediaRun
    {
        $settings = MediaSettings::normalize(['mode' => 'subs', 'workflow' => 'subtitles', ...$settings]);
        $media = MediaProject::factory()->create(['user_id' => $this->customer->id, 'status' => 'ready', 'settings' => $settings,
            'metadata' => ['duration' => 60, 'width' => 1280, 'height' => 720, 'audio' => true], ...$project]);
        $run = MediaRun::factory()->create(['media_project_id' => $media->id, 'phase' => 'analysis', 'status' => 'queued', 'settings' => $settings]);
        app(UsageLedger::class)->reserve($run);

        return $run;
    }

    public function test_brand_kit_saves_a_trimmed_logo_and_new_projects_start_with_its_choices(): void
    {
        $this->actingAs($this->customer);
        $this->getJson('/settings/brand')->assertOk()->assertJsonPath('brand.logo', null)->assertJsonPath('brand.defaults.mark', 'corner');
        $response = $this->post('/settings/brand/logo', ['logo' => $this->logo()], ['Accept' => 'application/json'])->assertOk();
        // 300×120 with a 50/20 px transparent margin → 200×80 visible logo.
        $response->assertJsonPath('brand.logo.width', 200)->assertJsonPath('brand.logo.height', 80);
        $kit = BrandKit::where('user_id', $this->customer->id)->firstOrFail();
        $this->assertTrue(Storage::disk('local')->exists($kit->logo_path));
        $this->get('/settings/brand/logo')->assertOk()->assertHeader('Content-Type', 'image/png');

        $this->putJson('/settings/brand', ['handle' => '@ZinRecap', 'outro_text' => '', 'defaults' => ['mark' => 'moving', 'corner' => 'bl', 'size' => 'l', 'opacity' => 0.6, 'outro' => true]])
            ->assertOk()->assertJsonPath('brand.handle', '@ZinRecap')->assertJsonPath('brand.defaults.mark', 'moving');
        $this->putJson('/settings/brand', ['handle' => '', 'defaults' => ['mark' => 'sideways', 'corner' => 'tr', 'size' => 'm', 'opacity' => 2, 'outro' => false]])
            ->assertUnprocessable()->assertJsonValidationErrors(['defaults.mark', 'defaults.opacity']);
        $defaults = MediaSettings::defaults($this->customer->id);
        $this->assertSame(['moving', 'bl', 'l', 0.6, true], [$defaults['brand_mark'], $defaults['brand_corner'], $defaults['brand_size'], $defaults['brand_opacity'], $defaults['brand_outro']]);

        $this->post('/settings/brand/logo', ['logo' => UploadedFile::fake()->create('logo.pdf', 10, 'application/pdf')], ['Accept' => 'application/json'])->assertUnprocessable();
        $path = $kit->logo_path;
        $this->deleteJson('/settings/brand/logo')->assertOk()->assertJsonPath('brand.logo', null);
        $this->assertFalse(Storage::disk('local')->exists($path));

        // Another customer cannot see this kit's logo, and removing a customer removes their kit.
        $this->post('/settings/brand/logo', ['logo' => $this->logo()], ['Accept' => 'application/json'])->assertOk();
        $this->actingAs(User::factory()->create())->get('/settings/brand/logo')->assertNotFound();
        $path = BrandKit::where('user_id', $this->customer->id)->value('logo_path');
        app(BrandKits::class)->purge($this->customer->id);
        $this->assertFalse(Storage::disk('local')->exists($path));
        $this->assertSame(0, BrandKit::count());
    }

    public function test_the_mark_outro_and_music_follow_the_plan_the_export_was_reserved_under(): void
    {
        $this->actingAs($this->customer);
        $this->post('/settings/brand/logo', ['logo' => $this->logo()], ['Accept' => 'application/json'])->assertOk();
        $this->putJson('/settings/brand', ['handle' => '@ZinRecap', 'defaults' => ['mark' => 'corner', 'corner' => 'tr', 'size' => 'm', 'opacity' => 0.8, 'outro' => true]])->assertOk();
        $track = MusicTrack::create(['title' => 'Night', 'mood' => 'suspense', 'path' => 'music/1-test.mp3', 'bytes' => 10, 'duration' => 30, 'active' => true]);
        Storage::disk('local')->put('music/1-test.mp3', 'mp3');
        $settings = ['brand_mark' => 'corner', 'brand_outro' => true, 'music_track' => (string) $track->id, 'music_volume' => 0.4];
        $directory = Storage::disk('local')->path('brand-test');
        @mkdir($directory, 0777, true);

        $this->assign(['brand_logo' => false, 'music' => false, 'subs' => true, 'mp4' => true]);
        $run = $this->mediaRun($settings);
        $plan = app(BrandComposer::class)->plan($run, MediaSettings::normalize($run->settings), $directory, 1280, 720, 60);
        $this->assertTrue($plan->empty(), 'A plan without the features adds nothing.');

        CustomerPackageAssignment::query()->delete();
        $this->assign(['brand_logo' => true, 'music' => true, 'subs' => true, 'mp4' => true]);
        $run = $this->mediaRun($settings);
        $this->assertTrue(MediaRenderer::planAllows($run, 'brand_logo'));
        // Render Preview has no reservation and follows the customer's current plan.
        $preview = new MediaRun(['media_project_id' => $run->media_project_id]);
        $preview->id = (string) Str::uuid();
        $preview->setRelation('project', $run->project);
        $this->assertTrue(MediaRenderer::planAllows($preview, 'music'));
        $this->assertFalse(MediaRenderer::planAllows($preview, 'post_kit'));
        $plan = app(BrandComposer::class)->plan($run, MediaSettings::normalize($run->settings), $directory, 1280, 720, 60, ['bottom' => 90, 'avoid' => 'tr']);
        $this->assertTrue($plan->hasMark() && $plan->hasOutro() && $plan->hasMusic());
        $this->assertSame('tl', $plan->corner, 'The ZATLAN watermark corner is kept free.');
        $this->assertFileExists($directory.'/outro.ass');
        $this->assertStringContainsString('နောက်ထပ် ဗီဒီယိုများအတွက်', file_get_contents($directory.'/outro.ass'));
        $this->assertSame(BrandPlan::OUTRO_SECONDS, $plan->extraSeconds());

        // A switched-off track is not used.
        $track->update(['active' => false]);
        $this->assertFalse(app(BrandComposer::class)->plan($run, MediaSettings::normalize($run->settings), $directory, 1280, 720, 60)->hasMusic());
    }

    public function test_brand_plan_builds_the_mark_outro_and_ducked_music_graph(): void
    {
        $frame = ['w' => 1920, 'h' => 1080, 'margin' => 38, 'top' => 0, 'bottom' => 100];
        $plan = new BrandPlan(mark: 'corner', corner: 'br', logo: 'logo.png', logoSize: [400, 100], text: '@me', outro: true, music: 'music.mp3', frame: $frame);
        $inputs = $plan->inputs(2);
        $this->assertSame(['-i', 'logo.png', '-stream_loop', '-1', '-i', 'music.mp3'], $inputs);
        [$w, $h] = $plan->markSize();
        $this->assertSame([282, 70], [$w, $h], 'Wide logos are limited to 2.6× the box height.');
        $this->assertSame([(string) (1920 - 282 - 38), (string) (1080 - 70 - 38 - 100)], $plan->markPosition($w, $h));
        $graph = $plan->finish('[pictured]', '[sound]', 60);
        foreach (['[2:v]format=rgba,split=2', 'concat=n=2:v=1:a=1', '[3:a]', 'sidechaincompress', 'atrim=duration=63', 'ass=outro.ass:fontsdir=fonts', '[v]', '[a]'] as $part) {
            $this->assertStringContainsString($part, $graph);
        }

        $moving = new BrandPlan(mark: 'moving', corner: 'tl', text: '@me', frame: $frame);
        $this->assertSame([[0.0, 9.0, 'tl'], [9.0, 18.0, 'br'], [18.0, 20.0, 'tr']], $moving->hopWindows(20));
        $script = $moving->markScript(20);
        $this->assertSame(3, substr_count($script, 'Dialogue:'));
        $this->assertStringContainsString('\an3\pos(1882,942)', $script);
        $this->assertSame('[pictured]ass=brand.ass:fontsdir=fonts[v]', (new BrandPlan(mark: 'center', text: '@me', frame: $frame))->finishVideo('[pictured]'));
        $logoMoving = new BrandPlan(mark: 'moving', corner: 'tr', logo: 'logo.png', logoSize: [100, 100], frame: $frame);
        $logoMoving->inputs(1);
        $this->assertStringContainsString("overlay=x='if(lt(mod(t,36),9),", $logoMoving->finishVideo('[pictured]'));
        $this->assertStringContainsString(':eval=frame', $logoMoving->finishVideo('[pictured]'));

        $none = BrandPlan::none();
        $this->assertTrue($none->empty());
        $this->assertSame('[pictured]null[v]', $none->finishVideo('[pictured]'));
        $this->assertSame('[sound]anull[a];[pictured]null[v]', $none->finish('[pictured]', '[sound]', 10));
    }

    public function test_post_captions_are_written_after_an_export_and_can_be_rewritten_a_few_times(): void
    {
        Queue::fake();
        $this->assign(['post_kit' => true, 'subs' => true, 'mp4' => true]);
        $run = $this->mediaRun(['narration_lang' => 'my'], ['output_path' => 'media/x/recap.mp4', 'status' => 'completed', 'title' => 'Ghost Ship',
            'lines' => [['index' => 0, 'start' => 0, 'end' => 4, 'text' => 'A ship appears in the fog.', 'subtitle_text' => 'သင်္ဘောတစ်စင်း မြူထဲမှ ပေါ်လာသည်။']]]);
        $project = $run->project;
        app(PostKits::class)->queueAfterExport($project, $run);
        Queue::assertPushed(GeneratePostKit::class, fn ($job) => $job->projectId === $project->id);
        $kit = MediaPostKit::where('media_project_id', $project->id)->firstOrFail();
        $this->assertSame(['queued', 'my'], [$kit->status, $kit->language]);

        $gemini = $this->mock(GeminiClient::class);
        $gemini->shouldReceive('structured')->once()->withArgs(function (array $input, array $schema, string $operation): bool {
            return $operation === 'post_kit' && str_contains($input[0]['text'], 'Burmese') && str_contains($input[1]['text'], 'သင်္ဘောတစ်စင်း') && in_array('youtube_tags', $schema['required'], true);
        })->andReturn(['facebook' => "မြူထဲက သင်္ဘော…\n\n#Recap", 'tiktok' => str_repeat('က', 300), 'youtube_title' => 'Ghost <Ship>', 'youtube_description' => 'Watch.',
            'youtube_tags' => ['ghost ship', '#horror', 'ghost ship', 'mystery']]);
        (new GeneratePostKit($project->id, $run->id))->handle(app(PostKits::class));
        $kit->refresh();
        $this->assertSame('ready', $kit->status);
        $this->assertSame(220, mb_strlen($kit->result['tiktok']));
        $this->assertSame('Ghost Ship', $kit->result['youtube_title']);
        $this->assertSame(['ghost ship', 'horror', 'mystery'], $kit->result['youtube_tags']);

        $this->actingAs($this->customer)->getJson('/media/projects/'.$project->id.'/post-kit')->assertOk()->assertJsonPath('postKit.status', 'ready')->assertJsonPath('postKit.regenerationsLeft', 5);
        $this->actingAs(User::factory()->create())->getJson('/media/projects/'.$project->id.'/post-kit')->assertNotFound();
        $this->actingAs($this->customer);
        for ($i = 0; $i < PostKits::REGENERATIONS; $i++) {
            $this->postJson('/media/projects/'.$project->id.'/post-kit', ['language' => 'en'])->assertOk()->assertJsonPath('postKit.status', 'queued');
            MediaPostKit::where('media_project_id', $project->id)->update(['status' => 'ready']);
        }
        $this->postJson('/media/projects/'.$project->id.'/post-kit', ['language' => 'en'])->assertStatus(429)->assertJsonPath('code', 'post_kit_limit');
        // Trying again after a failure is free.
        MediaPostKit::where('media_project_id', $project->id)->update(['status' => 'failed']);
        $this->postJson('/media/projects/'.$project->id.'/post-kit', ['language' => 'th'])->assertOk()->assertJsonPath('postKit.language', 'th');
        $this->postJson('/media/projects/'.$project->id.'/post-kit', ['language' => 'xx'])->assertUnprocessable();

        // A new export starts fresh, keeping the chosen language.
        app(PostKits::class)->queueAfterExport($project->fresh(), $run);
        $this->assertSame([0, 'th', 'queued'], [MediaPostKit::first()->regenerations, MediaPostKit::first()->language, MediaPostKit::first()->status]);
    }

    public function test_post_captions_wait_for_google_limits_and_need_the_plan_feature(): void
    {
        Queue::fake();
        $this->assign(['post_kit' => false, 'subs' => true, 'mp4' => true]);
        $run = $this->mediaRun([], ['output_path' => 'media/x/recap.mp4', 'status' => 'completed']);
        app(PostKits::class)->queueAfterExport($run->project, $run);
        $this->assertSame(0, MediaPostKit::count());
        Queue::assertNotPushed(GeneratePostKit::class);

        MediaPostKit::create(['media_project_id' => $run->project->id, 'media_run_id' => $run->id, 'status' => 'queued', 'language' => 'my']);
        $this->mock(GeminiClient::class)->shouldReceive('structured')->andThrow(new MediaFailure('provider_rate_limit', true, 40));
        $job = (new GeneratePostKit($run->project->id, $run->id))->withFakeQueueInteractions();
        $job->handle(app(PostKits::class));
        $job->assertReleased(40);
        $this->assertSame(['queued', 'provider_rate_limit'], [MediaPostKit::first()->status, MediaPostKit::first()->error_code]);
    }

    public function test_shorts_captions_must_cover_every_clip(): void
    {
        $this->assign(['post_kit' => true, 'shorts' => true, 'mp4' => true]);
        $run = $this->mediaRun(['workflow' => 'shorts', 'caption_lang' => 'original'], ['output_path' => 'media/x/short-1.mp4', 'status' => 'completed',
            'metadata' => ['duration' => 60, 'width' => 1280, 'height' => 720, 'audio' => true, 'shorts' => [['index' => 0, 'title' => 'One'], ['index' => 1, 'title' => 'Two']]],
            'lines' => [['index' => 0, 'title' => 'One', 'hook' => 'Wait for it', 'beats' => [['text' => 'hello']]], ['index' => 1, 'title' => 'Two', 'beats' => []]]]);
        $kit = MediaPostKit::create(['media_project_id' => $run->project->id, 'media_run_id' => $run->id, 'status' => 'running', 'language' => app(PostKits::class)->language($run->project)]);
        $this->assertSame('my', $kit->language, 'Shorts captions use the customer’s app language.');
        $gemini = $this->mock(GeminiClient::class);
        $gemini->shouldReceive('structured')->once()->andReturn(['facebook' => 'Two clips', 'clips' => [['clip' => 1, 'title' => 'A', 'caption' => 'a #x']]]);
        try {
            app(PostKits::class)->generate($kit);
            $this->fail('A missing clip was accepted.');
        } catch (MediaFailure $failure) {
            $this->assertSame('provider_response_invalid', $failure->reason);
        }
        $gemini->shouldReceive('structured')->once()->andReturn(['facebook' => 'Two clips', 'clips' => [['clip' => 2, 'title' => 'B', 'caption' => 'b'], ['clip' => 1, 'title' => 'A', 'caption' => 'a']]]);
        app(PostKits::class)->generate($kit);
        $this->assertSame([1, 2], array_column($kit->fresh()->result['clips'], 'clip'));
    }

    public function test_admin_uploads_background_music_that_customers_can_choose(): void
    {
        if (! is_file((string) config('media.ffmpeg'))) {
            $this->markTestSkipped('ffmpeg is not installed here.');
        }
        // 6 seconds of a quiet tone as a WAV file.
        $rate = 22050;
        $samples = '';
        for ($i = 0; $i < $rate * 6; $i++) {
            $samples .= pack('v', (int) (sin(2 * M_PI * 330 * $i / $rate) * 6000) & 0xFFFF);
        }
        $wav = tempnam(sys_get_temp_dir(), 'music').'.wav';
        file_put_contents($wav, 'RIFF'.pack('V', 36 + strlen($samples)).'WAVEfmt '.pack('VvvVVvv', 16, 1, 1, $rate, $rate * 2, 2, 16).'data'.pack('V', strlen($samples)).$samples);
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin, 'admin')->get('/admin/settings/music')->assertOk();
        $this->post('/admin/settings/music', ['file' => new UploadedFile($wav, 'night.wav', 'audio/wav', null, true), 'title' => 'Night Drive', 'mood' => 'suspense'], ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('tracks.0.title', 'Night Drive');
        $track = MusicTrack::firstOrFail();
        $this->assertStringEndsWith('.mp3', $track->path);
        $this->assertTrue(Storage::disk('local')->exists($track->path));
        $this->assertEqualsWithDelta(6, $track->duration, 0.3);
        $this->post('/admin/settings/music', ['file' => UploadedFile::fake()->create('notes.mp3', 5, 'audio/mpeg'), 'title' => 'Broken', 'mood' => 'calm'], ['Accept' => 'application/json'])->assertUnprocessable();

        $this->actingAs($this->customer, 'web')->get('/media/music/'.$track->id)->assertOk()->assertHeader('Content-Type', 'audio/mpeg');
        $this->assertSame('Night Drive', app(MusicLibrary::class)->catalog()[0]['title']);
        $this->actingAs($admin, 'admin')->patchJson('/admin/settings/music/'.$track->id, ['active' => false])->assertOk();
        $this->assertSame([], app(MusicLibrary::class)->catalog());
        $this->actingAs($this->customer, 'web')->get('/media/music/'.$track->id)->assertNotFound();
        $this->actingAs($admin, 'admin')->deleteJson('/admin/settings/music/'.$track->id)->assertOk()->assertJsonPath('tracks', []);
        $this->assertFalse(Storage::disk('local')->exists($track->path));
    }

    public function test_the_animated_end_card_has_its_buttons_motion_and_sound_per_style(): void
    {
        $card = fn (string $style, ?array $logo = [300, 300]) => new OutroCard($style, 1920, 1080, $logo, '@ZinRecap', 'Follow for more', 'Like ပေးပါ', 'Follow လုပ်ပါ', '#34E0A1');
        $pop = $card('pop');
        $front = $pop->front();
        foreach (['@ZinRecap', 'Follow for more', 'Like ပေးပါ', 'Follow လုပ်ပါ', '\t(', '\p1'] as $part) {
            $this->assertStringContainsString($part, $front);
        }
        // The accent colour is written as ASS &HBBGGRR& and the Like heart turns red when tapped.
        $this->assertStringContainsString('&HA1E034&', $front);
        $this->assertStringContainsString('&H5C3BFF&', $front);
        $this->assertStringContainsString('\fscx108', $pop->back());
        $this->assertStringContainsString('pow(max(0,1-(t-0.15)/0.55),3)', $pop->logoMotion()[1]);
        $this->assertStringContainsString('aevalsrc', (string) $pop->sound());
        $this->assertStringContainsString('anullsrc=r=48000:cl=stereo,atrim=duration=3', (string) $pop->sound());

        $minimal = $card('minimal');
        $this->assertNull($minimal->sound());
        $this->assertStringNotContainsString('Like ပေးပါ', $minimal->front());
        $this->assertStringNotContainsString('Dialogue:', $minimal->back());
        $this->assertStringStartsWith("'", $card('slide')->logoMotion()[0]);
        // Without a logo, a monogram of the channel name takes its place.
        $this->assertStringContainsString('}Z', $card('glow', null)->front());
        $this->assertNull($card('glow', null)->logoBox());

        // Brand Kit keeps the button labels and the default style and colour for new projects.
        $this->actingAs($this->customer);
        $this->putJson('/settings/brand', ['handle' => '@Zin', 'like_label' => 'Like ❤', 'follow_label' => 'Sub', 'defaults' => ['mark' => 'corner', 'corner' => 'tr', 'size' => 'm', 'opacity' => 0.8, 'outro' => true, 'outro_style' => 'glow', 'outro_color' => '#34e0a1']])
            ->assertOk()->assertJsonPath('brand.like_label', 'Like ❤')->assertJsonPath('brand.defaults.outro_color', '#34E0A1')->assertJsonPath('brand.placeholders.follow_label', 'Follow လုပ်ပါ');
        $defaults = MediaSettings::defaults($this->customer->id);
        $this->assertSame(['glow', '#34E0A1'], [$defaults['brand_outro_style'], $defaults['brand_outro_color']]);
        $this->putJson('/settings/brand', ['defaults' => ['mark' => 'corner', 'corner' => 'tr', 'size' => 'm', 'opacity' => 0.8, 'outro' => true, 'outro_style' => 'spin']])->assertUnprocessable();
    }
}
