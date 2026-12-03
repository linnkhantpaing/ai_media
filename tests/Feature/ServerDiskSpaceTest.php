<?php

namespace Tests\Feature;

use App\Exceptions\MediaFailure;
use App\Jobs\ImportYouTubeVideo;
use App\Models\AdminNotice;
use App\Models\MediaProject;
use App\Models\User;
use App\Services\Media\DiskSpace;
use App\Services\Media\MediaRuntime;
use App\Services\Media\YouTubeDownloader;
use App\Services\Media\YouTubeImports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A server short of working disk space is not the customer's storage limit: the customer gets
 * a "try again soon" message, the admin is told once, and a link import holds only the video's
 * real size (not the plan's largest size) once YouTube reports it.
 */
class ServerDiskSpaceTest extends TestCase
{
    use RefreshDatabase;

    private const MB = 1024 * 1024;

    private function freeSpace(float $bytes): void
    {
        $this->partialMock(DiskSpace::class, fn ($mock) => $mock->shouldReceive('free')->andReturn($bytes));
    }

    private function downloader(): YouTubeDownloader
    {
        $downloader = $this->mock(YouTubeDownloader::class);
        $downloader->shouldReceive('available')->andReturn(true);

        return $downloader;
    }

    public function test_a_full_server_disk_shows_its_own_message_and_tells_the_admin_once(): void
    {
        Queue::fake();
        config(['media.max_upload_bytes' => 2048 * self::MB]);
        $this->downloader();
        $this->freeSpace(300 * self::MB);
        $user = User::factory()->create();
        $request = fn () => $this->actingAs($user)->postJson('/media/projects/youtube', ['client_id' => (string) Str::uuid(), 'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ']);
        $request()->assertStatus(422)->assertJsonPath('code', 'server_disk_low');
        $request()->assertStatus(422)->assertJsonPath('code', 'server_disk_low');
        $this->assertSame(1, AdminNotice::where('kind', 'server_disk_low')->count());
        $this->assertSame(0, MediaProject::count());
    }

    public function test_a_link_import_needs_only_working_room_before_its_size_is_known(): void
    {
        Queue::fake();
        $this->downloader();
        // Before: a 2 GB plan needed 2 × 2 GB free just to accept the link. Now 512 MB of room is enough.
        $this->freeSpace(YouTubeImports::REQUEST_ROOM + DiskSpace::HEADROOM + self::MB);
        $this->actingAs(User::factory()->create())->postJson('/media/projects/youtube', ['client_id' => (string) Str::uuid(), 'url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'])->assertAccepted();
        Queue::assertPushed(ImportYouTubeVideo::class);
    }

    public function test_the_import_holds_the_real_size_and_checks_the_disk_for_it(): void
    {
        $project = MediaProject::factory()->create(['status' => 'importing', 'source_type' => 'youtube', 'source_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'title' => 'YouTube video',
            'expected_bytes' => 2048 * self::MB, 'storage_policy' => ['max_bytes' => 2048 * self::MB, 'max_duration' => 600, 'download_height' => 1080], 'storage_disk' => 'local']);
        $this->freeSpace(1024 * self::MB);
        $downloader = $this->downloader();
        $downloader->shouldReceive('inspect')->once()->andReturn(['title' => 'Small', 'duration' => 60, 'parts' => 2, 'bytes' => 100 * self::MB]);
        $held = null;
        $downloader->shouldReceive('download')->once()->andReturnUsing(function () use ($project, &$held): string {
            $held = (int) $project->fresh()->expected_bytes;
            throw new MediaFailure('youtube_unavailable');
        });
        (new ImportYouTubeVideo($project->id))->handle($downloader, app(MediaRuntime::class));
        // 100 MB (+5%) was held instead of 2 GB, and 2 × 105 MB fitted on the disk.
        $this->assertSame((int) ceil(100 * self::MB * 1.05), $held);
        $this->assertSame('youtube_unavailable', $project->fresh()->error_code);

        // A video bigger than the free disk is refused before downloading, with the server message.
        $big = MediaProject::factory()->create(['status' => 'importing', 'source_type' => 'youtube', 'source_url' => 'https://www.youtube.com/watch?v=aaaaaaaaaaa', 'title' => 'YouTube video',
            'expected_bytes' => 2048 * self::MB, 'storage_policy' => ['max_bytes' => 2048 * self::MB, 'max_duration' => 600, 'download_height' => 1080], 'storage_disk' => 'local']);
        $downloader = $this->downloader();
        $downloader->shouldReceive('inspect')->once()->andReturn(['title' => 'Big', 'duration' => 60, 'parts' => 1, 'bytes' => 900 * self::MB]);
        $downloader->shouldNotReceive('download');
        (new ImportYouTubeVideo($big->id))->handle($downloader, app(MediaRuntime::class));
        $this->assertSame(['import_failed', 'server_disk_low'], [$big->fresh()->status, $big->fresh()->error_code]);

        // Larger than the plan allows → too large (the customer's limit, not the server's).
        $huge = MediaProject::factory()->create(['status' => 'importing', 'source_type' => 'youtube', 'source_url' => 'https://www.youtube.com/watch?v=bbbbbbbbbbb', 'title' => 'YouTube video',
            'expected_bytes' => 200 * self::MB, 'storage_policy' => ['max_bytes' => 200 * self::MB, 'max_duration' => 600, 'download_height' => 1080], 'storage_disk' => 'local']);
        $downloader = $this->downloader();
        $downloader->shouldReceive('inspect')->once()->andReturn(['title' => 'Huge', 'duration' => 60, 'parts' => 1, 'bytes' => 300 * self::MB]);
        $downloader->shouldNotReceive('download');
        (new ImportYouTubeVideo($huge->id))->handle($downloader, app(MediaRuntime::class));
        $this->assertSame('too_large', $huge->fresh()->error_code);
    }

    public function test_the_size_estimate_adds_the_video_and_audio_formats(): void
    {
        $this->assertSame(150, YouTubeDownloader::estimatedBytes(['requested_formats' => [['filesize' => 100], ['filesize_approx' => 50]]]));
        $this->assertNull(YouTubeDownloader::estimatedBytes(['requested_formats' => [['filesize' => 100], ['format_id' => 'x']]]));
        $this->assertSame(70, YouTubeDownloader::estimatedBytes(['filesize_approx' => 70]));
        $this->assertNull(YouTubeDownloader::estimatedBytes([]));
    }
}
