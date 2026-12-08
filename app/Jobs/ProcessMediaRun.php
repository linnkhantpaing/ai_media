<?php

namespace App\Jobs;

use App\Exceptions\MediaAnalysisDeferred;
use App\Exceptions\MediaFailure;
use App\Models\MediaProject;
use App\Models\MediaRun;
use App\Services\AiUsage;
use App\Services\CustomerAccounts;
use App\Services\Media\MediaPipeline;
use App\Services\Media\MediaQueues;
use App\Services\Media\OperationsTelemetry;
use App\Services\Media\ProviderSettings;
use App\Services\UsageLedger;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessMediaRun implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 1800;

    public int $uniqueFor = 1860;

    /**
     * "ai" or "cpu" in the split queue layout (see MediaQueues); null in the single layout, where
     * this one job does every step as before. Jobs queued before an upgrade have no lane.
     */
    public ?string $lane = null;

    public function __construct(public string $runId)
    {
        $run = MediaRun::with('project')->find($runId);
        $this->lane = MediaQueues::lane($run);
        $this->onQueue(MediaQueues::queue($this->lane, $run));
    }

    public function retryUntil(): \DateTimeInterface
    {
        // Waiting for a provider's daily quota can take most of a day; the job keeps its place until then.
        return now()->addDays(3);
    }

    public function uniqueId(): string
    {
        // Each lane holds its own lock, so the AI job can hand the run to the CPU queue before it ends.
        return $this->lane ? $this->runId.':'.$this->lane : $this->runId;
    }

    public function handle(MediaPipeline $pipeline): void
    {
        // Every log line written while this video is processed carries its run and project, so the
        // admin Error Logs page can show everything that happened to one job.
        Log::withContext(['run' => $this->runId, 'lane' => $this->lane ?? 'media']);
        try {
            $this->process($pipeline);
        } finally {
            Log::withoutContext();
        }
    }

    private function process(MediaPipeline $pipeline): void
    {
        $run = MediaRun::find($this->runId);
        if (! $run || in_array($run->status, ['completed', 'cancelled', 'awaiting_review'], true)) {
            return;
        }
        Log::withContext(['project' => $run->media_project_id, 'phase' => $run->phase]);
        $project = MediaProject::find($run->media_project_id);
        app(AiUsage::class)->begin($project, $run, $run->phase);
        if (! $project || ! app(CustomerAccounts::class)->canProcess($project->user_id)) {
            $this->finish($run, 'failed', 'account_unavailable');

            return;
        }
        if (! app(UsageLedger::class)->claim($run)) {
            $this->release(10);

            return;
        }
        if (! $run->provider_revision_id) {
            MediaRun::whereKey($run->id)->whereNull('provider_revision_id')->update(['provider_revision_id' => app(ProviderSettings::class)->snapshot()]);
            $run->refresh();
        }
        app(ProviderSettings::class)->withRevision($run->provider_revision_id, function () use ($run, $pipeline): void {
            $artifacts = $run->artifacts ?? [];
            $attempt = (int) ($artifacts['processing_attempts_'.$run->phase] ?? 0) + 1;
            $artifacts['processing_attempts_'.$run->phase] = $attempt;
            unset($artifacts['retry_at']);
            // One speech model per video, so every line has the same voice. It changes only when
            // Google's limit blocks it for long; the lines are then voiced again with the next model.
            $settings = app(ProviderSettings::class);
            $speechModel = $settings->pickSpeechModel($artifacts['speech_model'] ?? null);
            if (($artifacts['speech_model'] ?? null) !== $speechModel) {
                if (isset($artifacts['speech_model'])) {
                    $artifacts['speech_model_switches'] = (int) ($artifacts['speech_model_switches'] ?? 0) + 1;
                    Log::info('Speech model switched', ['run' => $run->id, 'from' => $artifacts['speech_model'], 'to' => $speechModel]);
                }
                $artifacts['speech_model'] = $speechModel;
            }
            $settings->useSpeechModel($speechModel);
            $run->forceFill(['artifacts' => $artifacts])->save();
            try {
                $pipeline->check($run);
                if ($run->phase === 'analysis') {
                    $pipeline->analyze($run);
                }
                $run->refresh();
                if ($run->phase === 'generate' && $this->lane === 'ai' && MediaQueues::rendersOnCpu($run)) {
                    // Split layout: the AI worker voices the export, then the CPU worker separates and renders.
                    $pipeline->prepareVoices($run);
                    $this->handOff($run, $attempt);

                    return;
                }
                if ($run->phase === 'generate') {
                    $pipeline->generate($run);
                }
            } catch (MediaAnalysisDeferred) {
                $run->refresh();
                if ($run->cancel_requested) {
                    $this->finish($run, 'cancelled', null);

                    return;
                }
                $artifacts = $run->artifacts ?? [];
                $artifacts['processing_attempts_'.$run->phase] = max(0, $attempt - 1);
                $artifacts['analysis_continuations'] = (int) ($artifacts['analysis_continuations'] ?? 0) + 1;
                $run->forceFill(['status' => 'queued', 'artifacts' => $artifacts, 'error_code' => null])->save();
                MediaProject::whereKey($run->media_project_id)->where('active_run_id', $run->id)
                    ->where('status', '!=', 'cancel_requested')->update(['status' => 'queued', 'error_code' => null]);
                $this->release(1);
            } catch (MediaFailure $failure) {
                $run->refresh();
                if ($failure->reason === 'provider_model_unavailable' && ! $run->cancel_requested
                    && app(ProviderSettings::class)->pickSpeechModel($run->artifacts['speech_model'] ?? null) !== ($run->artifacts['speech_model'] ?? null)) {
                    // The speech model is no longer offered by Google: the video moves to the next one.
                    $artifacts = $run->artifacts ?? [];
                    $artifacts['processing_attempts_'.$run->phase] = max(0, $attempt - 1);
                    $run->forceFill(['status' => 'queued', 'artifacts' => $artifacts])->save();
                    $this->release(1);

                    return;
                }
                if (self::providerLimit($failure) && ! $run->cancel_requested) {
                    // Google's per-minute or per-day limit is a wait, not a failure: saved work (scenes,
                    // voices, catalog) is kept and the run continues when the limit resets.
                    $artifacts = $run->artifacts ?? [];
                    // When another speech model is free, the video moves to it right away instead of waiting.
                    $switch = app(ProviderSettings::class)->pickSpeechModel($artifacts['speech_model'] ?? null) !== ($artifacts['speech_model'] ?? null);
                    $delay = $switch ? 1 : max(5, $failure->retryAfter ?? 60);
                    $artifacts['processing_attempts_'.$run->phase] = max(0, $attempt - 1);
                    $artifacts['provider_waits'] = (int) ($artifacts['provider_waits'] ?? 0) + 1;
                    $artifacts['timing']['waits']['provider_limit'] = round((float) ($artifacts['timing']['waits']['provider_limit'] ?? 0) + $delay, 1);
                    $artifacts['retry_at'] = now()->addSeconds($delay)->toIso8601String();
                    $run->forceFill(['status' => 'retry_waiting', 'error_code' => $failure->reason, 'artifacts' => $artifacts])->save();
                    MediaProject::whereKey($run->media_project_id)->where('active_run_id', $run->id)
                        ->where('status', '!=', 'cancel_requested')->update(['status' => 'queued', 'error_code' => $failure->reason]);
                    app(OperationsTelemetry::class)->retryScheduled($run, $delay);
                    $this->release($delay);

                    return;
                }
                if ($run->phase === 'analysis' && $failure->retryable) {
                    $artifacts = $run->artifacts ?? [];
                    $checkpoint = count($artifacts['catalog'] ?? []).':'.count(array_filter($run->lines ?? [], fn (array $line): bool => isset($line['subtitle_text'])));
                    $attempt = ($artifacts['analysis_failure_checkpoint'] ?? null) === $checkpoint
                        ? (int) ($artifacts['analysis_failures_without_progress'] ?? 0) + 1 : 1;
                    $artifacts['analysis_failure_checkpoint'] = $checkpoint;
                    $artifacts['analysis_failures_without_progress'] = $attempt;
                    $run->forceFill(['artifacts' => $artifacts])->save();
                }
                if ($failure->reason === 'cancelled' || $run->cancel_requested) {
                    $this->finish($run, 'cancelled', null);
                } elseif ($failure->retryable && $attempt < $this->tries) {
                    $delay = $failure->retryAfter ?? ($attempt === 1 ? 15 : 45);
                    $artifacts = $run->artifacts ?? [];
                    $artifacts['timing']['waits']['retry'] = round((float) ($artifacts['timing']['waits']['retry'] ?? 0) + $delay, 1);
                    $run->forceFill(['status' => 'retry_waiting', 'error_code' => $failure->reason, 'artifacts' => $artifacts])->save();
                    MediaProject::whereKey($run->media_project_id)->where('active_run_id', $run->id)
                        ->where('status', '!=', 'cancel_requested')->update(['status' => 'queued', 'error_code' => $failure->reason]);
                    app(OperationsTelemetry::class)->retryScheduled($run, $delay);
                    $this->release($delay);
                } else {
                    $this->finish($run, 'failed', $failure->reason);
                }
            } catch (Throwable $exception) {
                Log::error('Media run failed', ['run' => $run->id, 'phase' => $run->phase, 'stage' => $run->stage, 'exception' => $exception::class,
                    'message' => mb_substr($exception->getMessage(), 0, 2000), 'at' => $exception->getFile().':'.$exception->getLine(),
                    'trace' => mb_substr($exception->getTraceAsString(), 0, 4000)]);
                $this->finish($run, 'failed', 'processing_failed');
            }
        });
    }

    /**
     * Queues the CPU part of the run and frees this AI worker. The run waits in line ("queued") with
     * its saved work; the attempt is not counted, as nothing failed.
     */
    private function handOff(MediaRun $run, int $attempt): void
    {
        $run->refresh();
        $next = new self($run->id);
        if ($next->lane !== 'cpu') {
            // Should not happen (the voices were just recorded); finish here rather than lose the run.
            app(MediaPipeline::class)->generate($run);

            return;
        }
        $artifacts = $run->artifacts ?? [];
        $artifacts['processing_attempts_'.$run->phase] = max(0, $attempt - 1);
        $run->forceFill(['status' => 'queued', 'artifacts' => $artifacts, 'error_code' => null])->save();
        MediaProject::whereKey($run->media_project_id)->where('active_run_id', $run->id)
            ->where('status', '!=', 'cancel_requested')->update(['status' => 'queued', 'error_code' => null]);
        dispatch($next);
    }

    public static function providerLimit(MediaFailure $failure): bool
    {
        return in_array($failure->reason, ['provider_rate_limit', 'provider_daily_limit'], true);
    }

    public function failed(?Throwable $exception): void
    {
        if ($run = MediaRun::find($this->runId)) {
            $this->finish($run, $run->cancel_requested ? 'cancelled' : 'failed', $run->cancel_requested ? null : 'media_timeout');
        }
    }

    private function finish(MediaRun $run, string $status, ?string $code): void
    {
        app(UsageLedger::class)->release($run);
        $run->forceFill(['status' => $status, 'error_code' => $code, 'finished_at' => now()])->save();
        MediaProject::whereKey($run->media_project_id)->where('active_run_id', $run->id)->update(['status' => $status, 'error_code' => $code]);
    }
}
