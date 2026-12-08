<?php

namespace App\Services\Media;

use App\Exceptions\MediaFailure;
use App\Models\MediaProject;
use App\Models\MediaRun;
use App\Support\MediaSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Separates the original background music while the customer reviews the script, so pressing
 * Generate finds it ready. The separation itself is the same as at Generate (same model, same file
 * and cache key); only the moment it starts changes. It runs as its own low-priority process,
 * outside the queue workers, one at a time on the server. If it is not finished, Generate waits for
 * it; if it fails or never ran, Generate separates as before.
 */
class EarlySeparation
{
    /** A heartbeat older than this means the process died without cleaning up. */
    public const STALE_SECONDS = 120;

    private const SLOT = 'media-early-separation-slot';

    public static function beatKey(string $projectId): string
    {
        return 'media-early-separation:'.$projectId;
    }

    /**
     * The running early separation of this project: its last progress (0-100) and whether its
     * heartbeat went quiet. Null when none is running.
     *
     * @return array{percent: int, stale: bool}|null
     */
    public static function status(string $projectId): ?array
    {
        $beat = Cache::get(self::beatKey($projectId));
        if (! is_array($beat) || ! isset($beat['at'])) {
            return null;
        }

        return ['percent' => (int) ($beat['percent'] ?? 0), 'stale' => time() - (int) $beat['at'] > self::STALE_SECONDS];
    }

    /** Only Translate and Existing Recap: they separate the whole source, which the script cannot change. */
    public function eligible(MediaRun $run, MediaProject $project, bool $atGenerate = false): bool
    {
        if (! config('media.early_separation') || (! $atGenerate && $run->status !== 'awaiting_review')) {
            return false;
        }
        $settings = MediaSettings::normalize($run->settings ?? []);

        return ! in_array($settings['workflow'], ['movie', 'shorts', 'subtitles'], true)
            && $settings['mode'] === 'dub' && $settings['output'] !== 'srt' && $settings['keep_background'] && ! MediaSettings::fastBackground($settings)
            && (float) ($project->metadata['duration'] ?? 0) > 0
            && app(MediaBackground::class)->available();
    }

    /**
     * Called when analysis is done, and (split queue layout) when an AI worker starts voicing an
     * export, so separation runs while the voices are made. Never throws: Generate separates as
     * before when this cannot start.
     */
    public function start(MediaRun $run, bool $atGenerate = false): void
    {
        try {
            $project = $run->project;
            if (! $project || ! $this->eligible($run, $project, $atGenerate)) {
                return;
            }
            $current = self::status($project->id);
            if (($current && ! $current['stale']) || Cache::has(self::SLOT)) {
                return;
            }
            $this->launch($project->id);
        } catch (Throwable $error) {
            Log::warning('Early separation not started', ['run' => $run->id, 'error' => $error::class]);
        }
    }

    /** Starts `php artisan media:separate-early` detached, at low CPU priority. */
    protected function launch(string $projectId): void
    {
        if (PHP_SAPI !== 'cli') {
            return;
        }
        $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('artisan')).' media:separate-early '.escapeshellarg($projectId);
        if (PHP_OS_FAMILY === 'Windows') {
            $process = popen('start "" /B /LOW '.$command.' <NUL >NUL 2>&1', 'r');
            if ($process !== false) {
                pclose($process);
            }

            return;
        }
        exec('nohup nice -n 10 '.$command.' </dev/null >/dev/null 2>&1 &');
    }

    /**
     * The work of the detached process. Returns what happened, for the log: done, busy (another
     * early separation holds the server's one slot), stopped (project gone or changed) or a failure code.
     */
    public function run(string $projectId): string
    {
        $project = MediaProject::find($projectId);
        if (! $project) {
            return 'stopped';
        }
        if (! Cache::add(self::SLOT, $projectId, self::STALE_SECONDS)) {
            return 'busy';
        }
        $percent = 0;
        $beat = function () use ($projectId, &$percent): void {
            Cache::put(self::beatKey($projectId), ['at' => time(), 'percent' => $percent], now()->addDay());
            Cache::put(self::SLOT, $projectId, self::STALE_SECONDS);
        };
        $beat();
        $checked = time();
        $cancelled = function () use ($project, $beat, &$checked): bool {
            if (time() - $checked < 5) {
                return false;
            }
            $checked = time();
            $beat();
            $fresh = MediaProject::query()->whereKey($project->id)->first(['id', 'source_path', 'fingerprint']);

            return ! $fresh || $fresh->source_path !== $project->source_path || $fresh->fingerprint !== $project->fingerprint;
        };
        $started = microtime(true);
        try {
            app(MediaBackground::class)->obtain($project, $cancelled, null, function (int $value) use ($beat, &$percent): void {
                if ($value !== $percent) {
                    $percent = $value;
                    $beat();
                }
            });
            $result = 'done';
        } catch (MediaFailure $failure) {
            $result = $failure->reason === 'cancelled' ? 'stopped' : $failure->reason;
        } catch (Throwable $error) {
            $result = 'error:'.class_basename($error);
        } finally {
            Cache::forget(self::beatKey($projectId));
            Cache::forget(self::SLOT);
        }
        Log::info('Early separation', ['project' => $projectId, 'result' => $result, 'seconds' => round(microtime(true) - $started, 1)]);

        return $result;
    }
}
