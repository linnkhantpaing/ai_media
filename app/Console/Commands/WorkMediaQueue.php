<?php

namespace App\Console\Commands;

use App\Models\MediaWorker;
use App\Services\Media\AutomaticMediaWorker;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class WorkMediaQueue extends Command
{
    public const DEFAULT_NAME = 'Media Worker 01';

    protected $signature = 'media:work {--name=Media Worker 01 : Friendly worker name} {--once : Process at most one job and exit} {--auto : Stop automatically after the saved idle period} {--queues= : Comma-separated queues for this worker only (overrides MEDIA_WORKER_QUEUES), e.g. media-inspect for a light worker}';

    protected $description = 'Run the media queue with an independent, durable worker heartbeat';

    /** Set when Supervisor (SIGTERM) or the console (Ctrl+C) asks the worker to stop. */
    protected bool $stopping = false;

    /** Ends the worker cleanly: the running child gets a short grace period, then the worker marks itself stopped. */
    public function requestStop(): void
    {
        $this->stopping = true;
    }

    /** Queues this worker takes: --queues, else the server's MEDIA_WORKER_QUEUES; unknown names are ignored. */
    private function queues(): array
    {
        $option = trim((string) ($this->hasOption('queues') ? $this->option('queues') : ''));
        $chosen = $option === '' ? [] : array_values(array_intersect(config('operations.queues'), array_map('trim', explode(',', $option))));

        return $chosen === [] ? config('operations.worker_queues') : $chosen;
    }

    protected function makeWorkerProcess(MediaWorker $worker): Process
    {
        $arguments = [PHP_BINARY, base_path('artisan'), 'queue:work',
            '--queue='.implode(',', $this->queues()), '--timeout=1800', '--tries=3', '--sleep=1',
            '--max-jobs=1', '--max-time=30', '--memory=512'];
        if ($this->option('once')) {
            $arguments[] = '--once';
        }

        return new Process($arguments, base_path(), ['MEDIA_WORKER_ID' => $worker->id], timeout: 1830);
    }

    public function handle(): int
    {
        $name = trim((string) $this->option('name'));
        if ($name === '' || mb_strlen($name) > 100) {
            $this->error('Worker name must contain 1–100 characters.');

            return self::FAILURE;
        }
        $automatic = (bool) $this->option('auto');
        // One lock per worker name, so a server can run several named workers (Supervisor numprocs)
        // while the same name never runs twice. The automatic and default-named worker share one lock.
        $lockPath = $automatic || $name === self::DEFAULT_NAME ? config('operations.worker_lock') : dirname(config('operations.worker_lock')).'/media-worker-'.substr(sha1(mb_strtolower($name)), 0, 16).'.lock';
        $lock = fopen($lockPath, 'c');
        if (! $lock) {
            $this->error('Unable to acquire the media worker lock.');

            return self::FAILURE;
        }
        $waitUntil = microtime(true) + ($automatic ? 5 : 0);
        do {
            $locked = flock($lock, LOCK_EX | LOCK_NB);
            if ($locked || microtime(true) >= $waitUntil) {
                break;
            }
            usleep(100000);
        } while (true);
        if (! $locked) {
            fclose($lock);
            $this->info($automatic ? 'A media worker is already active for this application.' : 'A media worker named "'.$name.'" is already running on this server.');

            return self::SUCCESS;
        }
        $worker = MediaWorker::create(['id' => (string) Str::uuid(), 'name' => $name,
            'queues' => $this->queues(), 'capacity' => 1, 'heartbeat_at' => now(), 'automatic' => $automatic, 'process_id' => getmypid()]);
        Cache::forget('media-auto-worker-starting');
        Cache::forget('media-auto-worker-error');
        $lastWorkAt = now()->timestamp;
        $exitCode = self::SUCCESS;
        $process = null;
        $this->info('Media worker registered; heartbeat reporting enabled.');
        // Without this, a Supervisor restart ends the process before `finally` runs and leaves the worker row "online".
        if (\defined('SIGTERM')) {
            $this->trap([SIGTERM, SIGINT, SIGQUIT], fn () => $this->requestStop());
        }
        try {
            do {
                if ($this->stopping) {
                    return $exitCode;
                }
                $policy = app(AutomaticMediaWorker::class)->policy();
                if ($automatic && (! $policy['enabled'] || (! app(AutomaticMediaWorker::class)->pending() && now()->timestamp - $lastWorkAt >= $policy['idleSeconds']))) {
                    return self::SUCCESS;
                }
                $process = $this->makeWorkerProcess($worker);
                try {
                    $process->start(function (string $type, string $buffer): void {
                        $this->output->write($buffer);
                    });
                    $next = 0;
                    $stopBy = null;
                    while ($process->isRunning()) {
                        if ($this->stopping) {
                            $stopBy ??= microtime(true) + (float) config('operations.worker_stop_grace');
                            if (microtime(true) >= $stopBy) {
                                $process->stop(5);
                                break;
                            }
                        }
                        $process->checkTimeout();
                        if ($automatic && app(AutomaticMediaWorker::class)->pending()) {
                            $lastWorkAt = now()->timestamp;
                        }
                        if (microtime(true) >= $next) {
                            $worker->update(['heartbeat_at' => now()]);
                            $next = microtime(true) + config('operations.heartbeat_interval');
                        }
                        usleep(250000);
                    }
                    $exitCode = $this->stopping ? self::SUCCESS : ($process->getExitCode() ?? self::FAILURE);
                    if ($this->stopping) {
                        return $exitCode;
                    }
                    if ($automatic && app(AutomaticMediaWorker::class)->pending()) {
                        $lastWorkAt = now()->timestamp;
                    }
                } catch (ProcessTimedOutException) {
                    $process->stop(5);
                    $exitCode = self::FAILURE;
                    $this->warn('Worker child exceeded its runtime limit; the supervisor will restart it.');
                }
                $worker->update(['heartbeat_at' => now(), 'current_task_id' => null,
                    'error_code' => $exitCode ? 'queue_worker_restarting' : null]);
                if ($this->option('once')) {
                    return $exitCode;
                }
                usleep(1000000);
            } while (true);
        } finally {
            if ($process && $process->isRunning()) {
                $process->stop(10);
            }
            $worker->update(['stopped_at' => now(), 'heartbeat_at' => now(), 'current_task_id' => null,
                'error_code' => $exitCode ? 'queue_worker_stopped' : null]);
            flock($lock, LOCK_UN);
            fclose($lock);
            if ($automatic) {
                app(AutomaticMediaWorker::class)->wake();
            }
        }
    }
}
