<?php

namespace App\Console\Commands;

use App\Models\MediaRun;
use App\Models\MediaTask;
use Illuminate\Console\Command;

/**
 * Shows where the time of recent runs went: queue wait, each stage, AI requests and waits.
 *
 *   php artisan media:timing            (last 5 runs)
 *   php artisan media:timing --limit=10
 */
class MediaTiming extends Command
{
    protected $signature = 'media:timing {--limit=5 : How many recent runs to show}';

    protected $description = 'Show the time each stage of recent video runs took';

    public function handle(): int
    {
        $runs = MediaRun::with('project')->whereNotNull('artifacts->timing')->latest('updated_at')->limit(max(1, (int) $this->option('limit')))->get();
        if ($runs->isEmpty()) {
            $this->info('No timed runs yet. Make a video, then run this again.');

            return self::SUCCESS;
        }
        foreach ($runs as $run) {
            $timing = $run->artifacts['timing'] ?? [];
            $task = MediaTask::where('media_run_id', $run->id)->latest('created_at')->first();
            $this->newLine();
            $this->line(sprintf('<fg=cyan>%s</>  %s · %s · video %ss · %s', mb_strimwidth((string) ($run->project?->title ?? '-'), 0, 50, '…'),
                $run->settings['workflow'] ?? '-', $run->status, round((float) ($run->project?->metadata['duration'] ?? 0)), $run->updated_at?->format('Y-m-d H:i')));
            $rows = [];
            if ($task) {
                $rows[] = ['queue wait (latest attempt)', $this->clock($task->queue_wait_seconds), ''];
            }
            foreach (['analysis', 'generate'] as $phase) {
                foreach ($timing['stages'][$phase] ?? [] as $stage => $seconds) {
                    $rows[] = [$phase.' · '.$stage, $this->clock($seconds), ''];
                }
                foreach ($timing['ai'][$phase] ?? [] as $name => $entry) {
                    $rows[] = ['  AI '.$phase.' · '.$name, $this->clock($entry['seconds']), $entry['count'] ? $entry['count'].' requests' : ''];
                }
            }
            foreach ($timing['waits'] ?? [] as $name => $seconds) {
                $rows[] = ['waited · '.$name, $this->clock($seconds), ''];
            }
            $this->table(['Step', 'Time', 'Note'], $rows);
        }
        $this->line('AI times are summed over requests; requests that run in parallel can add up to more than the stage.');

        return self::SUCCESS;
    }

    private function clock(mixed $seconds): string
    {
        $seconds = (float) ($seconds ?? 0);

        return $seconds >= 60 ? sprintf('%dm %02ds', intdiv((int) round($seconds), 60), (int) round($seconds) % 60) : round($seconds, 1).'s';
    }
}
