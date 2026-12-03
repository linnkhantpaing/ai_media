<?php

namespace App\Services\Media;

use App\Exceptions\MediaFailure;
use App\Services\AdminNotifications;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Working space on this server's own disk (uploads, downloads, renders before they go to
 * storage). Running short is a server problem, not the customer's plan: the customer is asked
 * to try again a little later and the admin is told once (per server, per 30 minutes).
 */
class DiskSpace
{
    /** Kept free on top of every request so the server itself never fills up. */
    public const HEADROOM = 100 * 1024 * 1024;

    public function free(): float
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory('media');

        return (float) (disk_free_space($disk->path('')) ?: 0);
    }

    /** Throws server_disk_low (and tells the admin) when $bytes plus the headroom do not fit. */
    public function ensure(int|float $bytes): void
    {
        $free = $this->free();
        if ($free >= $bytes + self::HEADROOM) {
            return;
        }
        $this->report($free, (float) $bytes + self::HEADROOM);
        throw new MediaFailure('server_disk_low');
    }

    /** A write failed part-way (the disk filled up during it). */
    public function failedWrite(): MediaFailure
    {
        $this->report($this->free(), self::HEADROOM);

        return new MediaFailure('server_disk_low');
    }

    private function report(float $free, float $needed): void
    {
        $server = gethostname() ?: 'server';
        if (! Cache::add('disk-low-notice:'.$server, true, now()->addMinutes(30))) {
            return;
        }
        $gb = fn (float $bytes): float => round($bytes / 1073741824, 2);
        Log::warning('Server disk space is low.', ['server' => $server, 'free_gb' => $gb($free), 'needed_gb' => $gb($needed)]);
        try {
            app(AdminNotifications::class)->publish('server:disk_low:'.$server, ['category' => 'jobs', 'kind' => 'server_disk_low', 'priority' => 'critical',
                'target_type' => 'workers', 'target_id' => null, 'reference' => $server, 'context' => ['server' => $server, 'free_gb' => $gb($free), 'needed_gb' => $gb($needed)]]);
        } catch (Throwable $error) {
            report($error);
        }
    }
}
