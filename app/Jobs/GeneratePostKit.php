<?php

namespace App\Jobs;

use App\Exceptions\MediaFailure;
use App\Models\MediaPostKit;
use App\Models\MediaProject;
use App\Services\AiUsage;
use App\Services\Brand\PostKits;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Writes the post captions for a finished export. Runs on the light queue (it is one short
 * text request); Google's per-minute or per-day limit is a wait, not a failure.
 */
class GeneratePostKit implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $timeout = 180;

    public int $uniqueFor = 600;

    public function __construct(public string $projectId, public string $runId)
    {
        $this->onQueue('media-inspect');
    }

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addDay();
    }

    public function uniqueId(): string
    {
        return $this->projectId;
    }

    public function handle(PostKits $kits): void
    {
        $kit = MediaPostKit::where('media_project_id', $this->projectId)->first();
        $project = MediaProject::find($this->projectId);
        if (! $kit || ! $project || ! in_array($kit->status, ['queued', 'running'], true) || (string) $kit->media_run_id !== $this->runId) {
            return;
        }
        app(AiUsage::class)->begin($project, null, 'post_kit');
        $kit->forceFill(['status' => 'running'])->save();
        try {
            $kits->generate($kit);
        } catch (MediaFailure $failure) {
            $waiting = in_array($failure->reason, ['provider_rate_limit', 'provider_daily_limit'], true);
            if (($waiting || ($failure->retryable && $this->attempts() < $this->tries)) && $this->job) {
                $kit->forceFill(['status' => 'queued', 'error_code' => $failure->reason])->save();
                $this->release(max(5, $failure->retryAfter ?? ($waiting ? 60 : 30)));

                return;
            }
            $kit->forceFill(['status' => 'failed', 'error_code' => $failure->reason])->save();
        } catch (Throwable $exception) {
            Log::error('Post captions failed', ['project' => $this->projectId, 'exception' => $exception::class]);
            $kit->forceFill(['status' => 'failed', 'error_code' => 'processing_failed'])->save();
        }
    }

    public function failed(?Throwable $exception): void
    {
        MediaPostKit::where('media_project_id', $this->projectId)->whereIn('status', ['queued', 'running'])->update(['status' => 'failed', 'error_code' => 'processing_failed']);
    }
}
