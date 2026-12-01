<?php

namespace App\Services\Media;

use App\Exceptions\MediaFailure;
use Illuminate\Support\Facades\Cache;

/**
 * Keeps requests to one Gemini model under the requests-per-minute the admin set, across every
 * worker and server (the slot is kept in the shared cache). Requests are spaced evenly instead of
 * bursting until Google answers 429. A short wait sleeps; a long one hands the job back to the
 * queue so the worker is free for other work.
 */
class ProviderPacer
{
    /** Longest wait (seconds) slept inside a job; longer waits release the job instead. */
    public const MAX_SLEEP = 75;

    public function __construct(private readonly ?\Closure $sleep = null) {}

    /** Seconds to wait before the next request to this model may be sent (0 when it may go now). */
    public function reserve(string $model, int $perMinute): float
    {
        if ($perMinute <= 0) {
            return 0.0;
        }
        $interval = 60 / $perMinute;
        $key = 'provider-pace:'.$model;

        return (float) Cache::lock($key.':lock', 5)->block(5, function () use ($key, $interval): float {
            $now = microtime(true);
            $slot = max($now, (float) Cache::get($key, 0));
            // A slot too far ahead is not taken: the job goes back to the queue and asks again later.
            if ($slot - $now <= self::MAX_SLEEP) {
                Cache::put($key, $slot + $interval, 600);
            }

            return max(0.0, $slot - $now);
        });
    }

    /** Waits for this model's next slot, or releases the job when the line is long. */
    public function wait(string $model, int $perMinute): void
    {
        $wait = $this->reserve($model, $perMinute);
        if ($wait <= 0) {
            return;
        }
        if ($wait > self::MAX_SLEEP) {
            throw new MediaFailure('provider_rate_limit', true, (int) ceil($wait));
        }
        ($this->sleep ?? fn (float $seconds) => usleep((int) round($seconds * 1000000)))($wait);
    }
}
