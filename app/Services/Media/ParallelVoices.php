<?php

namespace App\Services\Media;

use App\Models\MediaProject;
use App\Models\MediaRun;
use App\Services\AiUsage;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Support\Facades\Concurrency;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Voices the lines of a video in a few helper processes at once, before the usual line-by-line
 * voicing runs. Each helper makes exactly the same calls as the usual path (same speech model,
 * same take and retake rules, same cached files), so the usual path then finds every voice ready.
 * Nothing here decides how a voice sounds; it only changes how many lines are asked for at once.
 * A helper stops at its first problem (limit, error, cancel) and leaves that line, and the rest
 * of its share, to the usual path, which handles it exactly as before.
 */
class ParallelVoices
{
    public function prefetch(MediaProject $project, array $lines, array $settings, string $directory, ?string $runId): void
    {
        try {
            $tasks = $this->tasks($project, $lines, $settings, $directory, $runId);
            if ($tasks === []) {
                return;
            }
            $slots = count($tasks);
            $projectId = $project->id;
            $started = microtime(true);
            $voiced = 0;
            foreach (Concurrency::driver(config('media.ai_parallel_driver'))->run($tasks, (int) config('media.ai_parallel_timeout')) as $result) {
                $voiced += (int) ($result['voiced'] ?? 0);
                foreach ($result['meter'] ?? [] as $key => $entry) {
                    RunMeter::add((string) $key, (float) ($entry['seconds'] ?? 0), (int) ($entry['count'] ?? 0));
                }
            }
            Log::info('Parallel voices', ['project' => $projectId, 'run' => $runId, 'voiced' => $voiced, 'helpers' => $slots, 'seconds' => round(microtime(true) - $started, 1)]);
        } catch (Throwable $error) {
            Log::warning('Parallel voices stopped', ['project' => $project->id, 'run' => $runId, 'error' => $error::class,
                'reason' => $error instanceof ProcessTimedOutException ? 'timeout' : 'helper_failed']);
        }
    }

    /**
     * One task per helper, each with an even share of the lines that are not voiced yet. Empty when
     * parallel voices are off or there is nothing worth sharing.
     *
     * @return list<\Closure(): array>
     */
    public function tasks(MediaProject $project, array $lines, array $settings, string $directory, ?string $runId): array
    {
        $slots = (int) config('media.ai_parallel');
        if ($slots < 2) {
            return [];
        }
        $voices = app(MediaVoices::class);
        $pending = array_values(array_filter($lines, fn (array $line): bool => trim((string) ($line['text'] ?? '')) !== '' && ! $voices->cached($project, $line, $settings)));
        if (count($pending) < 2) {
            return [];
        }
        $slots = min($slots, count($pending));
        $groups = array_fill(0, $slots, []);
        foreach ($pending as $index => $line) {
            $groups[$index % $slots][] = $line;
        }
        // The exact provider set-up of this job (revision and chosen speech model), so every helper uses the same voice.
        $provider = Crypt::encrypt(app(ProviderSettings::class)->resolved());
        $usage = app(AiUsage::class)->snapshot();
        $projectId = $project->id;

        // Plain closures (not nested arrow functions): each must be rebuilt from its source in the helper.
        $tasks = [];
        foreach ($groups as $group) {
            $tasks[] = static function () use ($projectId, $group, $settings, $directory, $provider, $usage, $runId): array {
                return ParallelVoices::work($projectId, $group, $settings, $directory, $provider, $usage, $runId);
            };
        }

        return $tasks;
    }

    /**
     * One helper's share, run in its own process: voice and prepare each line as the usual path does.
     *
     * @return array{voiced: int, meter: array<string, array{seconds: float, count: int}>}
     */
    public static function work(string $projectId, array $lines, array $settings, string $directory, string $provider, array $usage, ?string $runId): array
    {
        $project = MediaProject::find($projectId);
        if (! $project) {
            return ['voiced' => 0, 'meter' => []];
        }
        app(AiUsage::class)->resume($usage);
        $stopped = fn (): bool => $runId !== null && MediaRun::whereKey($runId)->where('cancel_requested', true)->exists();
        $voiced = app(ProviderSettings::class)->withConfiguration(Crypt::decrypt($provider), function () use ($project, $lines, $settings, $directory, $stopped): int {
            $voices = app(MediaVoices::class);
            $voiced = 0;
            foreach ($lines as $line) {
                if ($stopped()) {
                    break;
                }
                try {
                    $voices->prepareScene($voices->line($project, $line, $settings, $stopped), $settings, $directory, $stopped);
                    $voiced++;
                } catch (Throwable) {
                    break;
                }
            }

            return $voiced;
        });

        return ['voiced' => $voiced, 'meter' => RunMeter::drain()];
    }
}
