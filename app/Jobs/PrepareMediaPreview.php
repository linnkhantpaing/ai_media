<?php

namespace App\Jobs;

use App\Exceptions\MediaFailure;
use App\Models\MediaPreview;
use App\Models\MediaProject;
use App\Services\AiUsage;
use App\Services\CustomerAccounts;
use App\Services\Media\MediaPreviews;
use App\Services\Media\MediaQueues;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class PrepareMediaPreview implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 1800;

    public int $uniqueFor = 1860;

    public function __construct(public string $previewId)
    {
        $this->onQueue(MediaQueues::ai());
    }

    /** A preview that waits on Google's limit keeps its place until the limit resets. */
    public function retryUntil(): \DateTimeInterface
    {
        return now()->addDays(2);
    }

    public function uniqueId(): string
    {
        return $this->previewId;
    }

    public function handle(MediaPreviews $service): void
    {
        // Log lines written while this preview is made carry its id (see admin Error Logs).
        Log::withContext(['preview' => $this->previewId]);
        try {
            $this->process($service);
        } finally {
            Log::withoutContext();
        }
    }

    private function process(MediaPreviews $service): void
    {
        $preview = MediaPreview::find($this->previewId);
        if (! $preview || in_array($preview->status, ['completed', 'cancelled'], true)) {
            return;
        }
        Log::withContext(['project' => $preview->media_project_id]);
        $project = MediaProject::find($preview->media_project_id);
        app(AiUsage::class)->begin($project, null, 'preview');
        if (! $project || ! app(CustomerAccounts::class)->canProcess($project->user_id)) {
            $preview->update(['status' => 'failed', 'error_code' => 'account_unavailable']);

            return;
        }
        try {
            $service->process($preview);
        } catch (MediaFailure $failure) {
            $preview->refresh();
            // Google's limit is a wait, not a failure; other retryable errors get a few tries.
            $limit = ProcessMediaRun::providerLimit($failure);
            $failures = (int) (($preview->result ?? [])['failures'] ?? 0) + ($limit ? 0 : 1);
            if ($failure->retryable && $this->job && ($limit || $failures < $this->tries) && ! $preview->cancel_requested) {
                $delay = max(5, $failure->retryAfter ?? 30);
                $preview->update(['status' => 'queued', 'error_code' => $failure->reason, 'result' => [...($preview->result ?? []), 'failures' => $failures, 'retryAt' => now()->addSeconds($delay)->toIso8601String()]]);
                $this->release($delay);

                return;
            }
            $preview->update(['status' => $failure->reason === 'cancelled' ? 'cancelled' : 'failed', 'error_code' => $failure->reason]);
        } catch (Throwable) {
            $preview->update(['status' => 'failed', 'error_code' => 'processing_failed']);
        }
    }

    public function failed(?Throwable $exception): void
    {
        MediaPreview::whereKey($this->previewId)->whereNotIn('status', ['completed', 'cancelled'])->update(['status' => 'failed', 'error_code' => 'processing_failed']);
    }
}
