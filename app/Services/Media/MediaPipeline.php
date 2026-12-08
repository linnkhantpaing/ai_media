<?php

namespace App\Services\Media;

use App\Exceptions\MediaFailure;
use App\Models\MediaProject;
use App\Models\MediaRun;
use App\Models\MediaTask;
use App\Services\Brand\PostKits;
use App\Services\UsageLedger;
use App\Support\MediaSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class MediaPipeline
{
    public function __construct(private MediaRuntime $runtime, private GeminiClient $gemini, private MediaRenderer $renderer) {}

    public function check(MediaRun $run): void
    {
        $run->refresh();
        $project = $run->project()->first();
        if (! $project || $project->active_run_id !== $run->id || $run->cancel_requested || $run->status === 'cancelled') {
            throw new MediaFailure('cancelled');
        }
    }

    public function directory(MediaRun $run): string
    {
        $relative = 'media/'.$run->media_project_id.'/runs/'.$run->id;
        Storage::disk('local')->makeDirectory($relative);

        return Storage::disk('local')->path($relative);
    }

    public function stage(MediaRun $run, string $key, bool $complete = false, int $stageProgress = 0): void
    {
        $this->check($run);
        $stages = $run->stages ?? [];
        $stages[$key] = $complete ? 'completed' : 'active';
        $stageProgress = $complete ? 100 : min(99, max(0, $stageProgress));
        if (! $complete && $run->stage === $key) {
            $stageProgress = min(99, max($stageProgress, (int) ($run->artifacts['stage_progress'] ?? 0)));
        }
        $finished = count(array_filter($stages, fn (string $state) => $state === 'completed'));
        $progress = min(99, (int) floor(($finished + ($complete ? 0 : $stageProgress / 100)) / max(1, count($stages)) * 100));
        $progress = min(99, max((int) $run->progress, $progress));
        $status = $run->phase === 'analysis' ? ($key === 'translate' ? 'translating' : 'analyzing') : 'rendering';
        $artifacts = [...($run->artifacts ?? []), 'stage_progress' => $stageProgress, 'timing' => self::timing($run->artifacts['timing'] ?? [], $run->phase, $key, $complete)];
        $run->forceFill(['stage' => $key, 'stages' => $stages, 'progress' => $progress, 'artifacts' => $artifacts, 'status' => $status, 'error_code' => null])->save();
        MediaProject::whereKey($run->media_project_id)->where('active_run_id', $run->id)
            ->where('status', '!=', 'cancel_requested')->update(['status' => $status, 'error_code' => null]);
    }

    /**
     * Measurement only: wall time of each stage (per phase) and the AI request time and pacing waits
     * collected by RunMeter since the last stage update. AI seconds are summed over requests, so they
     * can exceed the stage time when requests run in parallel.
     */
    public static function timing(array $timing, string $phase, string $key, bool $complete): array
    {
        $now = microtime(true);
        $open = $timing['open'][$phase.'.'.$key] ?? null;
        if (! $complete && $open === null) {
            $timing['open'][$phase.'.'.$key] = $now;
        }
        if ($complete && $open !== null) {
            $timing['stages'][$phase][$key] = round((float) ($timing['stages'][$phase][$key] ?? 0) + $now - (float) $open, 1);
            unset($timing['open'][$phase.'.'.$key]);
        }
        foreach (RunMeter::drain() as $name => $entry) {
            $previous = $timing['ai'][$phase][$name] ?? ['seconds' => 0.0, 'count' => 0];
            $timing['ai'][$phase][$name] = ['seconds' => round($previous['seconds'] + $entry['seconds'], 1), 'count' => $previous['count'] + $entry['count']];
        }

        return $timing;
    }

    /** Writes one log line with where this phase's time went (see "Run timing" in the log). */
    public static function reportTiming(MediaRun $run): void
    {
        $run->refresh();
        $timing = $run->artifacts['timing'] ?? [];
        $task = MediaTask::where('media_run_id', $run->id)->latest('created_at')->first();
        Log::info('Run timing', ['run' => $run->id, 'project' => $run->media_project_id, 'phase' => $run->phase,
            'workflow' => $run->settings['workflow'] ?? null, 'video_seconds' => round((float) ($run->project?->metadata['duration'] ?? 0), 1),
            'stages' => $timing['stages'][$run->phase] ?? [], 'ai' => $timing['ai'][$run->phase] ?? [], 'waits' => $timing['waits'] ?? [],
            'queue_wait' => $task?->queue_wait_seconds, 'processing' => $task?->processing_seconds]);
    }

    public function analyze(MediaRun $run): void
    {
        $this->check($run);
        $directory = $this->directory($run);
        $project = $run->project;
        if (($run->stages ?? []) === []) {
            $run->forceFill(['stages' => array_fill_keys(['prepare', 'transcribe', 'context', 'translate'], 'waiting'), 'started_at' => now()])->save();
        }
        if (isset($run->settings['workflow'])) {
            $this->stage($run, 'transcribe');
            $lines = app(RecapPlanner::class)->analyze($run, $directory, fn () => $this->check($run), fn (string $key, bool $done = false, int $percent = 0) => $this->stage($run, $key, $done, $percent));
            foreach (['prepare', 'transcribe', 'context', 'translate'] as $key) {
                $this->stage($run, $key, true);
            }
        } else {
            $this->stage($run, 'prepare');
            $audio = $directory.'/source.mp3';
            if (! is_file($audio) || filesize($audio) === 0) {
                $this->runtime->execute('ffmpeg', [
                    '-nostdin', '-v', 'error', '-y', '-i', app(MediaStorage::class)->materialize($project, $project->source_path),
                    '-vn', '-ac', '1', '-ar', '16000', '-b:a', '48k', '-f', 'mp3', $audio,
                ], timeout: 180, cancelled: fn () => $this->cancelled($run), progress: fn (int $percent) => $this->stage($run, 'prepare', false, $percent), duration: (float) $project->metadata['duration']);
            }
            $this->stage($run, 'prepare', true);
            $this->stage($run, 'transcribe');
            $lines = $run->lines ?? [];
            if ($lines === []) {
                $result = $this->gemini->transcribe($audio, $run->settings['source_lang']);
                $this->check($run);
                $lines = $this->validateTranscript($result['segments'] ?? null, (float) $project->metadata['duration']);
                $artifacts = $run->artifacts ?? [];
                $artifacts['context'] = mb_substr((string) ($result['summary'] ?? ''), 0, 8000);
                $run->forceFill(['lines' => $lines, 'artifacts' => $artifacts])->save();
            }
            $this->stage($run, 'transcribe', true);
            $this->stage($run, 'context');
            $this->stage($run, 'context', true);
            $this->stage($run, 'translate');
            foreach (array_chunk($lines, 30, true) as $chunk) {
                $pending = array_filter($chunk, fn (array $line) => trim((string) ($line['text'] ?? '')) === '');
                if ($pending === []) {
                    continue;
                }
                $response = $this->gemini->translate(array_values($pending), (string) ($run->artifacts['context'] ?? ''));
                $this->check($run);
                $translations = $response['translations'] ?? null;
                if (! is_array($translations) || count($translations) !== count($pending)) {
                    throw new MediaFailure('provider_response_invalid');
                }
                $seen = [];
                foreach ($translations as $translation) {
                    $index = $translation['index'] ?? null;
                    $text = $translation['text'] ?? null;
                    if (! is_int($index) || ! isset($pending[$index]) || isset($seen[$index]) || ! is_string($text) || trim($text) === '' || mb_strlen($text) > 1500) {
                        throw new MediaFailure('provider_response_invalid');
                    }
                    $lines[$index]['text'] = trim($text);
                    $seen[$index] = true;
                }
                $run->forceFill(['lines' => $lines])->save();
                $this->stage($run, 'translate', false, (int) floor(count(array_filter($lines, fn (array $line): bool => trim((string) ($line['text'] ?? '')) !== '')) / count($lines) * 100));
            }
            $this->stage($run, 'translate', true);
        }
        self::reportTiming($run);
        DB::transaction(function () use ($run, $lines): void {
            $current = MediaRun::lockForUpdate()->findOrFail($run->id);
            $project = MediaProject::lockForUpdate()->findOrFail($current->media_project_id);
            if ($current->cancel_requested || $project->active_run_id !== $current->id) {
                throw new MediaFailure('cancelled');
            }
            $review = $current->settings['review_before_render'];
            $project->forceFill(['lines' => array_values($lines), 'status' => $review ? 'awaiting_review' : 'rendering'])->save();
            $current->forceFill([
                'lines' => array_values($lines), 'status' => $review ? 'awaiting_review' : 'rendering', 'progress' => $review ? 100 : $current->progress,
                'phase' => $review ? 'analysis' : 'generate',
            ])->save();
        });
        $run->refresh();
        // Owner rule (2026-11-26): the AI work is done once the script is ready, so its minutes are
        // charged here. Exporting this run afterwards reuses the same usage record and is not charged
        // again; failed or cancelled analysis is still released without a charge.
        if ($run->status === 'awaiting_review') {
            app(UsageLedger::class)->settle($run);
            // While the customer reviews the script, the background music is separated in advance.
            app(EarlySeparation::class)->start($run);
        }
    }

    public function generate(MediaRun $run): void
    {
        $this->check($run);
        if (($run->settings['workflow'] ?? '') === 'shorts') {
            $this->generateShorts($run);

            return;
        }
        $this->generateStages($run, MediaQueues::voicesReady($run));
        $result = $this->renderer->render(
            $run, $this->directory($run),
            fn (string $stage, bool $done = false, int $percent = 0) => $this->stage($run, $stage, $done, $percent),
            fn () => $this->cancelled($run),
        );
        $this->check($run);
        $this->stage($run, 'store');
        $storage = app(MediaStorage::class);
        $project = $run->project;
        if ($result['video']) {
            $storage->publish($project, $result['video'], 'video/mp4');
        }
        if ($result['audio'] ?? null) {
            $storage->publish($project, $result['audio'], str_ends_with($result['audio'], '.mp3') ? 'audio/mpeg' : 'audio/wav');
        }
        $storage->publish($project, $result['subtitles'], 'application/x-subrip');
        if ($result['metadata']['styled'] ?? false) {
            $storage->publish($project, preg_replace('/\.srt$/', '.ass', $result['subtitles']), 'text/x-ssa');
        }
        $this->stage($run, 'store', true);
        self::reportTiming($run);
        $this->check($run);
        DB::transaction(function () use ($run, $result): void {
            $current = MediaRun::lockForUpdate()->findOrFail($run->id);
            $project = MediaProject::lockForUpdate()->findOrFail($run->media_project_id);
            if ($current->cancel_requested || $project->active_run_id !== $current->id) {
                throw new MediaFailure('cancelled');
            }
            $metadata = $project->metadata;
            $metadata['output'] = $result['metadata'];
            $project->forceFill([
                'status' => 'completed', 'error_code' => null, 'output_path' => $result['video'],
                'subtitle_path' => $result['subtitles'], 'audio_path' => $result['audio'] ?? null, 'metadata' => $metadata,
            ])->save();
            $current->forceFill(['status' => 'completed', 'progress' => 100, 'finished_at' => now()])->save();
            app(RetentionCleanup::class)->published($project);
            app(UsageLedger::class)->settle($current);
        });
        $this->afterExport($run);
    }

    /**
     * The export's stage list. A run continuing on the CPU worker after its voices were prepared
     * keeps the progress it already shows.
     */
    private function generateStages(MediaRun $run, bool $continuing): void
    {
        $keys = $run->settings['output'] === 'srt' ? ['subtitles', 'verify', 'store'] : ($run->settings['mode'] === 'dub' ? ['voice', 'subtitles', 'render', 'verify', 'store'] : ['subtitles', 'render', 'verify', 'store']);
        if ($run->settings['mode'] === 'dub' && $run->settings['output'] !== 'srt' && $run->settings['keep_background'] && ! MediaSettings::fastBackground($run->settings) && ! (in_array($run->settings['output'], ['mp3', 'wav'], true) && ($run->settings['audio_track'] ?? 'mix') === 'narration')) {
            array_unshift($keys, 'separate');
        }
        $existing = $run->stages ?? [];
        $stages = [];
        foreach ($keys as $key) {
            $stages[$key] = $existing[$key] ?? 'waiting';
        }
        $run->forceFill(['stages' => $stages, 'stage' => $continuing ? $run->stage : 'queued', 'progress' => $continuing ? $run->progress : 0,
            'artifacts' => [...($run->artifacts ?? []), 'stage_progress' => $continuing ? ($run->artifacts['stage_progress'] ?? 0) : 0]])->save();
    }

    /**
     * Split queue layout, on an AI worker: voices every line of the export (the Gemini part of the
     * voice stage) and records that they are ready, so the CPU worker only separates and encodes.
     * The background separation starts alongside when it can (see EarlySeparation).
     */
    public function prepareVoices(MediaRun $run): void
    {
        $this->check($run);
        if (! MediaQueues::needsVoices($run) || MediaQueues::voicesReady($run)) {
            return;
        }
        $this->generateStages($run, false);
        app(EarlySeparation::class)->start($run, true);
        $this->stage($run, 'voice');
        $this->renderer->prepareVoices($run, $this->directory($run), fn () => $this->cancelled($run), fn (int $percent) => $this->stage($run, 'voice', false, $percent));
        $this->check($run);
        $run->refresh();
        $run->forceFill(['artifacts' => [...($run->artifacts ?? []), 'voices_ready' => MediaQueues::voiceSignature($run)]])->save();
    }

    /** Shorts export: every included clip becomes its own MP4 with a poster; the first clip is the project video. */
    private function generateShorts(MediaRun $run): void
    {
        $existing = $run->stages ?? [];
        $stages = [];
        foreach (['render', 'verify', 'store'] as $key) {
            $stages[$key] = $existing[$key] ?? 'waiting';
        }
        $run->forceFill(['stages' => $stages, 'stage' => 'queued', 'progress' => 0, 'artifacts' => [...($run->artifacts ?? []), 'stage_progress' => 0]])->save();
        $clips = app(ShortsRenderer::class)->render($run, $this->directory($run),
            fn (string $stage, bool $done = false, int $percent = 0) => $this->stage($run, $stage, $done, $percent), fn () => $this->cancelled($run));
        $this->check($run);
        $this->stage($run, 'store');
        $storage = app(MediaStorage::class);
        $project = $run->project;
        foreach ($clips as $index => $clip) {
            $storage->publish($project, $clip['path'], 'video/mp4');
            $storage->publish($project, $clip['poster'], 'image/jpeg');
            $this->stage($run, 'store', false, (int) floor(($index + 1) / count($clips) * 100));
        }
        $this->stage($run, 'store', true);
        self::reportTiming($run);
        $this->check($run);
        DB::transaction(function () use ($run, $clips): void {
            $current = MediaRun::lockForUpdate()->findOrFail($run->id);
            $project = MediaProject::lockForUpdate()->findOrFail($run->media_project_id);
            if ($current->cancel_requested || $project->active_run_id !== $current->id) {
                throw new MediaFailure('cancelled');
            }
            $metadata = $project->metadata;
            $metadata['shorts'] = $clips;
            $metadata['output'] = ['format' => 'shorts', 'count' => count($clips), 'width' => $clips[0]['width'], 'height' => $clips[0]['height'],
                'duration' => round(array_sum(array_column($clips, 'duration')), 2), 'bytes' => array_sum(array_column($clips, 'bytes')), 'segments' => count($clips)];
            $project->forceFill(['status' => 'completed', 'error_code' => null, 'output_path' => $clips[0]['path'], 'subtitle_path' => null, 'audio_path' => null, 'metadata' => $metadata])->save();
            $current->forceFill(['status' => 'completed', 'progress' => 100, 'finished_at' => now()])->save();
            app(RetentionCleanup::class)->published($project);
            app(UsageLedger::class)->settle($current);
        });
        $this->afterExport($run);
    }

    /** Post captions are written in the background once the export is saved; a failure there never affects the video. */
    private function afterExport(MediaRun $run): void
    {
        try {
            $project = MediaProject::find($run->media_project_id);
            if ($project && $project->status === 'completed') {
                app(PostKits::class)->queueAfterExport($project, $run);
            }
        } catch (\Throwable $error) {
            report($error);
        }
    }

    private function cancelled(MediaRun $run): bool
    {
        try {
            $this->check($run);

            return false;
        } catch (MediaFailure) {
            return true;
        }
    }

    private function validateTranscript(mixed $segments, float $duration): array
    {
        if (! is_array($segments) || count($segments) > 500) {
            throw new MediaFailure('provider_response_invalid');
        }
        if ($segments === []) {
            throw new MediaFailure('no_speech');
        }
        $result = [];
        $previous = 0.0;
        foreach ($segments as $segment) {
            $start = $segment['start'] ?? null;
            $end = $segment['end'] ?? null;
            $text = $segment['source_text'] ?? null;
            if (! is_numeric($start) || ! is_numeric($end) || ! is_string($text) || trim($text) === '' || mb_strlen($text) > 1500) {
                throw new MediaFailure('provider_response_invalid');
            }
            $start = (float) $start;
            $end = (float) $end;
            if (! is_finite($start) || ! is_finite($end) || $start < $previous - 0.05 || $start < 0 || $end <= $start || $end > $duration + 0.5) {
                throw new MediaFailure('provider_response_invalid');
            }
            $start = max($previous, $start);
            $end = min($duration, $end);
            if ($end - $start < 0.01) {
                throw new MediaFailure('provider_response_invalid');
            }
            $result[] = ['index' => count($result), 'start' => $start, 'end' => $end, 'source_text' => trim($text), 'text' => ''];
            $previous = $end;
        }

        return $result;
    }
}
