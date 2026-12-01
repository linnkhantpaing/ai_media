<?php

namespace App\Services\Media;

use App\Models\MediaRun;
use App\Models\MediaTask;
use App\Models\MediaWorker;

/**
 * Where a waiting run stands in line and roughly when it starts: runs queued before it, shared
 * between the workers that are online, times the recent average run length.
 */
class QueueEstimate
{
    /** Minutes assumed per run before there is any history. */
    public const DEFAULT_MINUTES = 6;

    public function for(MediaRun $run): ?array
    {
        if ($run->status !== 'queued') {
            return null;
        }
        $ahead = MediaRun::where('status', 'queued')->where('id', '!=', $run->id)->where('updated_at', '<', $run->updated_at)->count();
        $workers = max(1, MediaWorker::whereNull('stopped_at')->where('heartbeat_at', '>=', now()->subSeconds((int) config('operations.heartbeat_ttl', 45)))->count());

        return ['position' => $ahead + 1, 'minutes' => (int) max(1, ceil(($ahead + 1) / $workers * $this->averageMinutes()))];
    }

    /** Average length of the last finished runs, kept for a minute so polling stays cheap. */
    public function averageMinutes(): float
    {
        return cache()->remember('queue-estimate:average', 60, function (): float {
            $durations = MediaTask::where('source_key', 'like', 'run:%')->where('status', 'completed')->whereNotNull('started_at')->whereNotNull('finished_at')
                ->latest('finished_at')->limit(30)->get(['started_at', 'finished_at'])
                ->map(fn (MediaTask $task): float => max(0, $task->started_at->diffInSeconds($task->finished_at, true)) / 60)
                ->filter(fn (float $minutes): bool => $minutes > 0 && $minutes < 180);

            return $durations->isEmpty() ? (float) self::DEFAULT_MINUTES : round($durations->avg(), 1);
        });
    }
}
