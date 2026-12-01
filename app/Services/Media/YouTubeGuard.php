<?php

namespace App\Services\Media;

use App\Exceptions\MediaFailure;
use App\Services\AdminNotifications;
use App\Services\Library\LibrarySettings;
use App\Support\YouTubeUrl;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Protects the server's YouTube access, so YouTube does not block it for downloading too much:
 *  1. a video downloaded once is kept for a few days and reused for the next customer (no download);
 *  2. each plan can cap link imports per day (Admin → Packages);
 *  3. the whole platform caps downloads per hour and spaces them out;
 *  4. after several "confirm you're not a bot" answers in a row, link imports pause by themselves
 *     and the admin is told;
 *  5. a plan limited to 720p downloads 720p, not 1080p.
 * Imports run on the web server's "media-inspect" queue, so the cache lives on that server's disk.
 */
class YouTubeGuard
{
    public const DIRECTORY = 'youtube-cache';

    public function settings(): array
    {
        return app(LibrarySettings::class)->current()['imports'];
    }

    public static function isYouTube(string $url): bool
    {
        return ! YouTubeUrl::isArchive($url);
    }

    public static function key(string $url): string
    {
        return (YouTubeUrl::isArchive($url) ? 'archive:' : 'youtube:').YouTubeUrl::id($url);
    }

    /** Download height for a plan: 720p when the plan's output is capped at 720p, else 1080p. */
    public static function height(?array $definition): int
    {
        return (int) ($definition['max_resolution'] ?? 0) === 720 ? 720 : 1080;
    }

    /** A kept copy of this video at least as sharp as needed, or null. */
    public function cached(string $url, int $height): ?object
    {
        $row = DB::table('youtube_source_cache')->where('source_key', self::key($url))->where('height', '>=', $height)
            ->where('expires_at', '>', now())->orderBy('height')->first();
        if ($row && ! is_file(Storage::disk('local')->path($row->path))) {
            DB::table('youtube_source_cache')->where('id', $row->id)->delete();

            return null;
        }

        return $row;
    }

    /**
     * Checks a new link import before the project is created. A kept copy needs no download, so it
     * skips every limit. Returns true when the video comes from the cache.
     */
    public function admit(int $userId, string $url, int $height, ?array $definition): bool
    {
        if ($this->cached($url, $height)) {
            return true;
        }
        if (! self::isYouTube($url)) {
            return false;
        }
        $settings = $this->settings();
        if ($this->pausedUntil()) {
            throw new MediaFailure('youtube_paused');
        }
        $hour = 'youtube-downloads:'.now()->format('YmdH');
        if ($settings['hourly_max'] > 0 && (int) Cache::get($hour, 0) >= $settings['hourly_max']) {
            throw new MediaFailure('youtube_busy');
        }
        $daily = isset($definition['youtube_daily_limit']) && $definition['youtube_daily_limit'] !== null ? (int) $definition['youtube_daily_limit'] : null;
        $day = 'youtube-imports:'.$userId.':'.now()->toDateString();
        if ($daily !== null && (int) Cache::get($day, 0) >= $daily) {
            throw new MediaFailure('youtube_daily_limit');
        }
        foreach ([$hour => now()->addHours(2), $day => now()->addDays(2)] as $key => $until) {
            Cache::add($key, 0, $until);
            Cache::increment($key);
        }

        return false;
    }

    /** Spaces downloads across the platform (seconds set in admin); sleeps until this one's turn. */
    public function pace(?\Closure $sleep = null): void
    {
        $gap = (int) $this->settings()['gap_seconds'];
        if ($gap <= 0) {
            return;
        }
        $wait = (float) Cache::lock('youtube-pace:lock', 5)->block(5, function () use ($gap): float {
            $now = microtime(true);
            $slot = max($now, (float) Cache::get('youtube-pace', 0));
            Cache::put('youtube-pace', $slot + $gap, 3600);

            return max(0.0, $slot - $now);
        });
        if ($wait > 0) {
            ($sleep ?? fn (float $seconds) => usleep((int) round($seconds * 1000000)))(min($wait, 600));
        }
    }

    public function pausedUntil(): ?int
    {
        $until = (int) Cache::get('youtube-paused-until', 0);

        return $until > now()->timestamp ? $until : null;
    }

    public function resume(): void
    {
        Cache::forget('youtube-paused-until');
        Cache::forget('youtube-blocks');
        app(AdminNotifications::class)->resolve('youtube:paused');
    }

    public function succeeded(): void
    {
        Cache::forget('youtube-blocks');
    }

    /** YouTube asked to "confirm you're not a bot": after several in a row, link imports pause. */
    public function blocked(): void
    {
        $settings = $this->settings();
        Cache::add('youtube-blocks', 0, now()->addDay());
        $count = Cache::increment('youtube-blocks');
        if ($settings['pause_after'] > 0 && $count >= $settings['pause_after']) {
            $until = now()->addMinutes(max(1, (int) $settings['pause_minutes']));
            Cache::put('youtube-paused-until', $until->timestamp, $until);
            Cache::forget('youtube-blocks');
            Log::warning('YouTube link imports paused after repeated bot checks.', ['until' => $until->toIso8601String()]);
            app(AdminNotifications::class)->publish('youtube:paused', ['category' => 'jobs', 'kind' => 'youtube_paused', 'priority' => 'critical',
                'target_type' => 'library', 'target_id' => null, 'reference' => 'YouTube imports', 'context' => ['until' => $until->toIso8601String(), 'blocks' => $count]]);
        }
    }

    /** Keeps the imported source for the next customer who imports the same video. */
    public function remember(string $url, int $height, string $file, string $title, float $duration): void
    {
        $settings = $this->settings();
        if ($settings['cache_days'] <= 0 || $settings['cache_gb'] <= 0 || ! is_file($file)) {
            return;
        }
        $relative = self::DIRECTORY.'/'.sha1(self::key($url)).'-'.$height.'.mp4';
        $local = Storage::disk('local');
        $local->makeDirectory(self::DIRECTORY);
        if (! @copy($file, $local->path($relative))) {
            return;
        }
        DB::table('youtube_source_cache')->upsert([[
            'source_key' => self::key($url), 'height' => $height, 'path' => $relative, 'bytes' => (int) filesize($file),
            'title' => mb_substr($title, 0, 300), 'duration' => round($duration, 3), 'hits' => 0,
            'last_used_at' => now(), 'expires_at' => now()->addDays($settings['cache_days']), 'created_at' => now(), 'updated_at' => now(),
        ]], ['source_key', 'height'], ['path', 'bytes', 'title', 'duration', 'last_used_at', 'expires_at', 'updated_at']);
        $this->prune();
    }

    /** Copies a kept video to a new project's source path; a reused video stays kept longer. */
    public function restore(object $row, string $destination): bool
    {
        $source = Storage::disk('local')->path($row->path);
        if (! is_file($source)) {
            DB::table('youtube_source_cache')->where('id', $row->id)->delete();

            return false;
        }
        File::ensureDirectoryExists(dirname($destination));
        if (! @copy($source, $destination)) {
            return false;
        }
        DB::table('youtube_source_cache')->where('id', $row->id)->update(['hits' => DB::raw('hits + 1'), 'last_used_at' => now(),
            'expires_at' => now()->addDays(max(1, (int) $this->settings()['cache_days'])), 'updated_at' => now()]);

        return true;
    }

    /** Removes expired copies, then the least recently used ones while the cache is over its size. */
    public function prune(): void
    {
        $local = Storage::disk('local');
        foreach (DB::table('youtube_source_cache')->where('expires_at', '<=', now())->get() as $row) {
            $local->delete($row->path);
            DB::table('youtube_source_cache')->where('id', $row->id)->delete();
        }
        $budget = (int) round($this->settings()['cache_gb'] * 1073741824);
        $total = (int) DB::table('youtube_source_cache')->sum('bytes');
        foreach (DB::table('youtube_source_cache')->orderBy('last_used_at')->get() as $row) {
            if ($total <= $budget) {
                break;
            }
            $local->delete($row->path);
            DB::table('youtube_source_cache')->where('id', $row->id)->delete();
            $total -= (int) $row->bytes;
        }
    }

    /** Status for the admin page. */
    public function status(): array
    {
        return ['paused_until' => ($until = $this->pausedUntil()) ? now()->setTimestamp($until)->toIso8601String() : null,
            'downloads_this_hour' => (int) Cache::get('youtube-downloads:'.now()->format('YmdH'), 0),
            'cache_files' => (int) DB::table('youtube_source_cache')->where('expires_at', '>', now())->count(),
            'cache_bytes' => (int) DB::table('youtube_source_cache')->where('expires_at', '>', now())->sum('bytes'),
            'cache_hits' => (int) DB::table('youtube_source_cache')->sum('hits')];
    }
}
