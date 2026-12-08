<?php

namespace App\Services\Media;

use App\Exceptions\MediaFailure;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class MediaRuntime
{
    public function available(): bool
    {
        return is_file(config('media.ffmpeg')) && is_file(config('media.ffprobe'));
    }

    public function execute(string $tool, array $arguments, ?string $directory = null, int $timeout = 120, ?callable $cancelled = null, ?callable $progress = null, ?float $duration = null): string
    {
        $binary = config('media.'.$tool);
        if (! is_string($binary) || ! is_file($binary)) {
            throw new MediaFailure('media_tools_missing');
        }
        $reporting = $tool === 'ffmpeg' && $progress && $duration > 0;
        if ($reporting) {
            $arguments = ['-progress', 'pipe:2', '-nostats', ...$arguments];
        }
        $process = new Process([$binary, ...$arguments], $directory, timeout: $timeout);
        try {
            $buffer = '';
            $lastPercent = -1;
            $lastReport = 0.0;
            if ($reporting) {
                $progress(0);
            }
            $process->start(function (string $type, string $output) use ($reporting, $progress, $duration, &$buffer, &$lastPercent, &$lastReport): void {
                if (! $reporting || $type !== Process::ERR) {
                    return;
                }
                $buffer .= $output;
                while (($end = strpos($buffer, "\n")) !== false) {
                    $line = substr($buffer, 0, $end);
                    $buffer = substr($buffer, $end + 1);
                    if (preg_match('/^out_time_us=(\d+)/', $line, $match)) {
                        $percent = min(99, max(0, (int) floor((int) $match[1] / 1000000 / $duration * 100)));
                        if ($percent > $lastPercent && microtime(true) - $lastReport >= 0.5) {
                            $lastPercent = $percent;
                            $lastReport = microtime(true);
                            $progress($percent);
                        }
                    }
                }
                $buffer = substr($buffer, -8192);
            });
            $lastCheck = 0.0;
            while ($process->isRunning()) {
                $process->checkTimeout();
                if ($cancelled && microtime(true) - $lastCheck > 0.5) {
                    $lastCheck = microtime(true);
                    if ($cancelled()) {
                        $process->stop(1);
                        throw new MediaFailure('cancelled');
                    }
                }
                usleep(100000);
            }
        } catch (ProcessTimedOutException) {
            $process->stop(1);
            throw new MediaFailure('media_timeout');
        } finally {
            if ($process->isRunning()) {
                $process->stop(1);
            }
        }
        if (! $process->isSuccessful()) {
            // Keep the tool's own message for diagnosis; customers still see the generic code.
            Log::warning('Media tool failed.', ['tool' => $tool, 'exit_code' => $process->getExitCode(),
                'error' => mb_substr(trim(preg_replace('/^(?:frame|fps|stream_|bitrate|total_size|out_time|dup_frames|drop_frames|speed|progress)=.*$/m', '', $process->getErrorOutput()) ?? ''), -1500)]);
            throw new MediaFailure('invalid_media');
        }

        if ($reporting) {
            $progress(100);
        }

        return $process->getOutput();
    }

    /**
     * Runs several commands of one tool, at most $parallel at a time, with the same checks as
     * execute(): timeout per command, cancellation and failures. $finished($key) is called as each
     * command completes successfully. Each command is the same as when run alone, so the files
     * produced are the same; only more of them are made at once.
     *
     * @param  array<int|string, list<string>>  $commands
     */
    public function executeAll(string $tool, array $commands, int $parallel, int $timeout = 120, ?callable $cancelled = null, ?callable $finished = null): void
    {
        $binary = config('media.'.$tool);
        if (! is_string($binary) || ! is_file($binary)) {
            throw new MediaFailure('media_tools_missing');
        }
        $waiting = $commands;
        $running = [];
        $lastCheck = 0.0;
        try {
            while ($waiting !== [] || $running !== []) {
                while (count($running) < max(1, $parallel) && $waiting !== []) {
                    if ($cancelled && $cancelled()) {
                        throw new MediaFailure('cancelled');
                    }
                    $key = array_key_first($waiting);
                    $process = new Process([$binary, ...$waiting[$key]], timeout: $timeout);
                    unset($waiting[$key]);
                    $process->start();
                    $running[$key] = $process;
                }
                foreach ($running as $key => $process) {
                    $process->checkTimeout();
                    if ($process->isRunning()) {
                        continue;
                    }
                    unset($running[$key]);
                    if (! $process->isSuccessful()) {
                        Log::warning('Media tool failed.', ['tool' => $tool, 'exit_code' => $process->getExitCode(),
                            'error' => mb_substr(trim($process->getErrorOutput()), -1500)]);
                        throw new MediaFailure('invalid_media');
                    }
                    $finished && $finished($key);
                }
                if ($cancelled && microtime(true) - $lastCheck > 0.5) {
                    $lastCheck = microtime(true);
                    if ($cancelled()) {
                        throw new MediaFailure('cancelled');
                    }
                }
                if ($running !== []) {
                    usleep(50000);
                }
            }
        } catch (ProcessTimedOutException) {
            throw new MediaFailure('media_timeout');
        } finally {
            foreach ($running as $process) {
                if ($process->isRunning()) {
                    $process->stop(1);
                }
            }
        }
    }

    public function probe(string $file): array
    {
        try {
            return json_decode($this->execute('ffprobe', [
                '-v', 'error', '-protocol_whitelist', 'file,pipe', '-show_format', '-show_streams', '-of', 'json', $file,
            ], timeout: 45), true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new MediaFailure('invalid_media');
        }
    }

    public function capabilities(): array
    {
        return [
            'mediaReady' => $this->available(),
            'aiReady' => app(ProviderSettings::class)->ready(),
            'backgroundSeparation' => app(MediaBackground::class)->available(),
            'fastBackground' => (bool) config('media.fast_background'),
            'voices' => config('media.voices'),
            'youtubeReady' => app(YouTubeDownloader::class)->available(),
            'youtubeImport' => (bool) config('media.youtube_import'),
        ];
    }
}
