<?php

namespace Tests\Feature;

use App\Exceptions\MediaFailure;
use App\Jobs\ProcessMediaRun;
use App\Models\MediaProject;
use App\Models\MediaRun;
use App\Models\User;
use App\Services\Media\GeminiClient;
use App\Services\Media\MediaNarrationFit;
use App\Services\Media\MediaPipeline;
use App\Services\Media\ProviderSettings;
use App\Services\UsageLedger;
use App\Support\MediaSettings;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class SpeechModelFallbackTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'server-key-for-testing-only-1234';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->admin = User::factory()->create(['is_admin' => true]);
        config(['media.gemini_key' => self::KEY, 'media.gemini_model' => 'gemini-test-flash', 'media.gemini_tts_model' => 'gemini-main-tts']);
        Http::preventStrayRequests();
    }

    private function useFallbacks(array $fallbacks): void
    {
        $settings = app(ProviderSettings::class);
        $settings->save([...$settings->current(), 'speech_fallbacks' => $fallbacks], $settings->revision(), $this->admin->id);
    }

    /** Puts a model on Google's limit for this many seconds, as a 429 would. */
    private function limit(string $model, int $seconds): void
    {
        Cache::put(GeminiClient::quotaKey(self::KEY, $model), now()->timestamp + $seconds, $seconds);
    }

    public function test_admin_saves_an_ordered_list_of_discovered_fallback_speech_models(): void
    {
        Http::fake(['*/models*' => Http::response(['models' => [
            ['name' => 'models/gemini-backup-tts', 'displayName' => 'Backup', 'supportedGenerationMethods' => ['generateContent']],
            ['name' => 'models/gemini-older-tts', 'displayName' => 'Older', 'supportedGenerationMethods' => ['generateContent']],
        ]])]);
        $current = app(ProviderSettings::class)->present();
        $draft = collect($current)->only(['revision', 'enabled', 'text_models', 'speech_model', 'voice', 'speech_rate', 'voice_volume', 'timeout'])->all() + [
            'credentials' => array_map(fn (array $key): array => collect($key)->only(['id', 'label', 'enabled'])->all(), $current['credentials']),
        ];
        $this->actingAs($this->admin, 'admin')->postJson('/admin/settings/providers/models', $draft)->assertOk();

        // The main model is never repeated as its own fallback.
        $this->putJson('/admin/settings/providers', [...$draft, 'speech_fallbacks' => ['gemini-older-tts', 'gemini-backup-tts', 'gemini-main-tts']])->assertOk();
        $this->assertSame(['gemini-older-tts', 'gemini-backup-tts'], app(ProviderSettings::class)->present()['speech_fallbacks']);
        $this->assertSame(['gemini-main-tts', 'gemini-older-tts', 'gemini-backup-tts'], app(ProviderSettings::class)->speechModels());

        $draft['revision'] = app(ProviderSettings::class)->revision();
        $this->putJson('/admin/settings/providers', [...$draft, 'speech_fallbacks' => ['gemini-unknown-tts']])->assertUnprocessable()->assertJsonValidationErrors('speech_fallbacks');
        $this->putJson('/admin/settings/providers', [...$draft, 'speech_fallbacks' => ['gemini-test-flash']])->assertUnprocessable()->assertJsonValidationErrors('speech_fallbacks.0');
    }

    public function test_a_video_keeps_its_model_and_moves_to_the_next_only_when_google_blocks_it_for_long(): void
    {
        $this->useFallbacks(['gemini-backup-tts', 'gemini-older-tts']);
        $settings = app(ProviderSettings::class);
        $this->assertSame('gemini-main-tts', $settings->pickSpeechModel());

        // A short per-minute wait is waited out: the voice does not change.
        $this->limit('gemini-main-tts', 60);
        $this->assertSame('gemini-main-tts', $settings->pickSpeechModel('gemini-main-tts'));

        // The daily limit moves new and running videos to the next model in the admin's order.
        $this->limit('gemini-main-tts', 19 * 3600);
        $this->assertSame('gemini-backup-tts', $settings->pickSpeechModel());
        $this->assertSame('gemini-backup-tts', $settings->pickSpeechModel('gemini-main-tts'));

        // A video already on a fallback stays on it, even when an earlier model frees up.
        Cache::forget(GeminiClient::quotaKey(self::KEY, 'gemini-main-tts'));
        $this->assertSame('gemini-older-tts', $settings->pickSpeechModel('gemini-older-tts'));

        // When every model is blocked, the one that frees up first is used.
        $this->limit('gemini-main-tts', 5 * 3600);
        $this->limit('gemini-backup-tts', 3 * 3600);
        $this->limit('gemini-older-tts', 9 * 3600);
        $this->assertSame('gemini-backup-tts', $settings->pickSpeechModel('gemini-older-tts'));
    }

    public function test_a_speech_model_at_its_daily_limit_does_not_block_text_requests(): void
    {
        $this->actingAs($this->admin, 'admin');
        $this->useFallbacks([]);
        $this->limit('gemini-main-tts', 19 * 3600);
        Http::fake(['*interactions' => Http::response(['steps' => [['type' => 'model_output', 'content' => [['type' => 'text', 'text' => json_encode(['text' => 'short'])]]]]])]);

        $this->assertSame('short', app(GeminiClient::class)->shorten('A line', 2));
        Http::assertSent(fn ($request): bool => $request['model'] === 'gemini-test-flash');
    }

    public function test_a_run_moves_to_the_fallback_model_at_once_instead_of_waiting_for_the_daily_reset(): void
    {
        $this->useFallbacks(['gemini-backup-tts']);
        $project = MediaProject::factory()->create(['metadata' => ['duration' => 60, 'audio' => true], 'settings' => MediaSettings::normalize(['workflow' => 'translate', 'mode' => 'dub'])]);
        $run = MediaRun::factory()->create(['media_project_id' => $project->id, 'settings' => $project->settings, 'phase' => 'generate']);
        $project->update(['active_run_id' => $run->id]);
        app(UsageLedger::class)->reserve($run);

        $models = [];
        $pipeline = Mockery::mock(MediaPipeline::class);
        $pipeline->shouldReceive('check');
        $pipeline->shouldReceive('generate')->twice()->andReturnUsing(function () use (&$models): void {
            $models[] = app(ProviderSettings::class)->resolved()['speech_model'];
            if (count($models) === 1) {
                $this->limit('gemini-main-tts', 19 * 3600);
                throw new MediaFailure('provider_daily_limit', true, 19 * 3600);
            }
        });
        $queue = Mockery::mock(Job::class);
        $queue->shouldReceive('release')->once()->with(1);
        $queue->shouldReceive('isReleased', 'isDeletedOrReleased', 'hasFailed')->andReturnFalse();
        foreach (range(1, 2) as $attempt) {
            $job = new ProcessMediaRun($run->id);
            $job->setJob($queue);
            $job->handle($pipeline);
        }

        $this->assertSame(['gemini-main-tts', 'gemini-backup-tts'], $models);
        $run->refresh();
        $this->assertSame('gemini-backup-tts', $run->artifacts['speech_model']);
        $this->assertSame(1, $run->artifacts['speech_model_switches']);
    }

    public function test_built_in_speech_fallbacks_follow_the_admin_list_and_a_retired_model_moves_the_video_on(): void
    {
        config(['media.auto_speech_fallbacks' => ['gemini-backup-tts', 'gemini-auto-tts']]);
        $this->useFallbacks(['gemini-backup-tts']);
        $settings = app(ProviderSettings::class);
        $this->assertSame(['gemini-main-tts', 'gemini-backup-tts', 'gemini-auto-tts'], $settings->speechModels());
        $this->assertSame(['gemini-auto-tts'], $settings->present()['auto_speech_fallbacks']);

        $project = MediaProject::factory()->create(['metadata' => ['duration' => 60, 'audio' => true], 'settings' => MediaSettings::normalize(['workflow' => 'translate', 'mode' => 'dub'])]);
        $run = MediaRun::factory()->create(['media_project_id' => $project->id, 'settings' => $project->settings, 'phase' => 'generate']);
        $project->update(['active_run_id' => $run->id]);
        app(UsageLedger::class)->reserve($run);
        $this->limit('gemini-backup-tts', 19 * 3600);

        // Google answers 404 for the main speech model: it is skipped and the video moves on at once.
        Http::fake(['*interactions' => Http::response(['error' => ['code' => 404]], 404)]);
        $models = [];
        $pipeline = Mockery::mock(MediaPipeline::class);
        $pipeline->shouldReceive('check');
        $pipeline->shouldReceive('generate')->twice()->andReturnUsing(function () use (&$models): void {
            $models[] = app(ProviderSettings::class)->resolved()['speech_model'];
            if (count($models) === 1) {
                app(GeminiClient::class)->speech('line', 'Orus', '', sys_get_temp_dir().'/unused.wav');
            }
        });
        $queue = Mockery::mock(Job::class);
        $queue->shouldReceive('release')->once()->with(1);
        foreach (range(1, 2) as $attempt) {
            $job = new ProcessMediaRun($run->id);
            $job->setJob($queue);
            $job->handle($pipeline);
        }
        $this->assertSame(['gemini-main-tts', 'gemini-auto-tts'], $models);
        $this->assertNotSame('failed', $run->fresh()->status);
        $this->assertSame('gemini-auto-tts', $run->fresh()->artifacts['speech_model']);
    }

    public function test_a_speed_fit_measured_with_a_fallback_model_still_counts_as_ready_for_export(): void
    {
        $this->useFallbacks(['gemini-backup-tts']);
        $project = MediaProject::factory()->create(['metadata' => ['duration' => 60, 'audio' => true], 'settings' => MediaSettings::normalize(['workflow' => 'movie', 'mode' => 'dub'])]);
        $lines = [['index' => 0, 'scene_id' => 'a', 'text' => 'Line', 'start' => 0, 'end' => 5]];
        $settings = app(ProviderSettings::class);
        $onPage = MediaNarrationFit::signature($project, $lines, $project->settings);

        // The fit preview ran while the main model was at its daily limit.
        $this->limit('gemini-main-tts', 19 * 3600);
        $measured = $settings->withRevision($settings->revision(), function () use ($settings, $project, $lines): string {
            $settings->useSpeechModel($settings->pickSpeechModel());
            $this->assertSame('gemini-backup-tts', $settings->resolved()['speech_model']);

            return MediaNarrationFit::signature($project, $lines, $project->settings);
        });

        $this->assertSame($onPage, $measured, 'Export is not blocked by a fallback used for measuring.');
    }
}
