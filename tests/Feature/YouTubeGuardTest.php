<?php

namespace Tests\Feature;

use App\Exceptions\MediaFailure;
use App\Jobs\ImportYouTubeVideo;
use App\Jobs\InspectMediaProject;
use App\Models\AdminNotice;
use App\Models\MediaProject;
use App\Models\User;
use App\Services\Library\LibrarySettings;
use App\Services\Media\MediaRuntime;
use App\Services\Media\YouTubeDownloader;
use App\Services\Media\YouTubeGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class YouTubeGuardTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';

    private const OTHER = 'https://www.youtube.com/watch?v=aaaaaaaaaaa';

    private function imports(array $values): void
    {
        $settings = app(LibrarySettings::class);
        $settings->update(User::factory()->create(['is_admin' => true]), $settings->current()['revision'], fn (array $config) => [...$config, 'imports' => [...$config['imports'], ...$values]], 'imports_saved');
    }

    private function keep(string $url, int $height, int $bytes = 1024, ?int $days = null): void
    {
        $file = Storage::disk('local')->path('guard-test-'.$height.'.mp4');
        Storage::disk('local')->put('guard-test-'.$height.'.mp4', str_repeat('v', $bytes));
        app(YouTubeGuard::class)->remember($url, $height, $file, 'Kept video', 95.5);
        if ($days !== null) {
            DB::table('youtube_source_cache')->where('source_key', YouTubeGuard::key($url))->where('height', $height)->update(['expires_at' => now()->addDays($days)]);
        }
    }

    protected function tearDown(): void
    {
        Storage::disk('local')->deleteDirectory(YouTubeGuard::DIRECTORY);
        foreach ([720, 1080] as $height) {
            Storage::disk('local')->delete('guard-test-'.$height.'.mp4');
        }
        parent::tearDown();
    }

    public function test_plan_daily_limit_and_platform_hourly_cap_apply_but_a_kept_video_skips_them(): void
    {
        $guard = app(YouTubeGuard::class);
        $this->imports(['hourly_max' => 3]);
        $plan = ['youtube_daily_limit' => 2];
        $this->assertFalse($guard->admit(1, self::URL, 1080, $plan));
        $this->assertFalse($guard->admit(1, self::OTHER, 1080, $plan));
        try {
            $guard->admit(1, self::URL, 1080, $plan);
            $this->fail('The daily limit was ignored.');
        } catch (MediaFailure $failure) {
            $this->assertSame('youtube_daily_limit', $failure->reason);
        }
        // Another customer still has their own allowance, until the platform's hour is full.
        $this->assertFalse($guard->admit(2, self::URL, 1080, null));
        try {
            $guard->admit(3, self::URL, 1080, null);
            $this->fail('The hourly cap was ignored.');
        } catch (MediaFailure $failure) {
            $this->assertSame('youtube_busy', $failure->reason);
        }
        // A video kept from a recent import needs no download, so no limit applies.
        $this->keep(self::URL, 1080);
        $this->assertTrue($guard->admit(1, self::URL, 1080, $plan));
        $this->assertTrue($guard->admit(3, self::URL, 720, null));
        // 0 = no YouTube imports on that plan (in a new hour, so the platform cap is not the reason).
        \Illuminate\Support\Facades\Cache::forget('youtube-downloads:'.now()->format('YmdH'));
        $this->expectExceptionObject(new MediaFailure('youtube_daily_limit'));
        $guard->admit(9, self::OTHER, 1080, ['youtube_daily_limit' => 0]);
    }

    public function test_repeated_bot_checks_pause_link_imports_and_tell_the_admin(): void
    {
        $guard = app(YouTubeGuard::class);
        $this->imports(['pause_after' => 3, 'pause_minutes' => 30]);
        $guard->blocked();
        $guard->blocked();
        $guard->succeeded();
        $guard->blocked();
        $guard->blocked();
        $this->assertNull($guard->pausedUntil());
        $guard->blocked();
        $this->assertEqualsWithDelta(now()->addMinutes(30)->timestamp, $guard->pausedUntil(), 2);
        $this->assertSame('youtube_paused', AdminNotice::where('dedupe_key', 'youtube:paused')->value('kind'));
        try {
            $guard->admit(1, self::URL, 1080, null);
            $this->fail('A paused import was accepted.');
        } catch (MediaFailure $failure) {
            $this->assertSame('youtube_paused', $failure->reason);
        }
        // archive.org is not YouTube and keeps working while YouTube is paused.
        $this->assertFalse($guard->admit(1, 'https://archive.org/details/night_of_the_living_dead', 1080, null));

        $this->actingAs(User::factory()->create(['is_admin' => true]), 'admin')->postJson('/admin/settings/media-library/imports/resume')->assertOk()->assertJsonPath('imports.paused_until', null);
        $this->assertFalse($guard->admit(1, self::URL, 1080, null));
    }

    public function test_the_cache_matches_quality_renews_on_reuse_and_stays_within_its_size(): void
    {
        $guard = app(YouTubeGuard::class);
        $this->imports(['cache_days' => 7, 'cache_gb' => 1]);
        $this->keep(self::URL, 720);
        // A 720p copy serves a 720p plan but not a 1080p one.
        $this->assertNotNull($guard->cached(self::URL, 720));
        $this->assertNull($guard->cached(self::URL, 1080));
        $row = $guard->cached(self::URL, 720);
        DB::table('youtube_source_cache')->where('id', $row->id)->update(['expires_at' => now()->addDay()]);
        $target = Storage::disk('local')->path('guard-restore/source.mp4');
        $this->assertTrue($guard->restore($guard->cached(self::URL, 720), $target));
        $this->assertFileExists($target);
        $this->assertGreaterThan(now()->addDays(6), \Carbon\Carbon::parse(DB::table('youtube_source_cache')->where('id', $row->id)->value('expires_at')));
        $this->assertSame(1, (int) DB::table('youtube_source_cache')->where('id', $row->id)->value('hits'));
        Storage::disk('local')->deleteDirectory('guard-restore');

        // Over the size budget the least recently used copy goes first; expired copies always go.
        $this->imports(['cache_gb' => 0]);
        DB::table('youtube_source_cache')->update(['expires_at' => now()->subMinute()]);
        $guard->prune();
        $this->assertSame(0, DB::table('youtube_source_cache')->count());
        $this->assertSame([], Storage::disk('local')->files(YouTubeGuard::DIRECTORY));
    }

    public function test_downloads_are_spaced_across_the_platform(): void
    {
        $this->imports(['gap_seconds' => 20]);
        $slept = [];
        $guard = app(YouTubeGuard::class);
        $guard->pace(function (float $seconds) use (&$slept): void {
            $slept[] = $seconds;
        });
        $guard->pace(function (float $seconds) use (&$slept): void {
            $slept[] = $seconds;
        });
        $this->assertCount(1, $slept);
        $this->assertEqualsWithDelta(20, $slept[0], 0.5);
        $this->assertSame(720, YouTubeGuard::height(['max_resolution' => 720]));
        $this->assertSame(1080, YouTubeGuard::height(null));
    }

    public function test_a_kept_video_is_imported_without_contacting_youtube(): void
    {
        Queue::fake();
        $this->keep(self::URL, 1080, 4096);
        $project = MediaProject::factory()->create(['status' => 'importing', 'source_type' => 'youtube', 'source_url' => self::URL, 'title' => 'YouTube video',
            'storage_policy' => ['max_bytes' => 10485760, 'max_duration' => 600, 'download_height' => 1080], 'storage_disk' => 'local']);
        $downloader = $this->mock(YouTubeDownloader::class);
        $downloader->shouldNotReceive('inspect');
        $downloader->shouldNotReceive('download');
        (new ImportYouTubeVideo($project->id))->handle($downloader, app(MediaRuntime::class));
        $project->refresh();
        $this->assertSame(['validating', 'Kept video'], [$project->status, $project->title]);
        $this->assertSame(4096, (int) $project->expected_bytes);
        $this->assertFileExists(Storage::disk('local')->path($project->source_path));
        Queue::assertPushed(InspectMediaProject::class, fn ($job) => $job->projectId === $project->id);
        Storage::disk('local')->deleteDirectory('media/'.$project->id);
    }
}
