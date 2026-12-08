<?php

namespace Tests\Feature;

use App\Jobs\PrepareMediaPreview;
use App\Jobs\ProcessMediaRun;
use App\Jobs\RunMediaCleanup;
use App\Models\MediaProject;
use App\Models\MediaRun;
use App\Models\MediaWorker;
use App\Services\Media\MediaQueues;
use App\Services\Media\QueueEstimate;
use App\Support\MediaSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class MediaQueuesTest extends TestCase
{
    use RefreshDatabase;

    private function makeRun(array $settings = [], string $phase = 'generate', float $duration = 60, array $artifacts = []): MediaRun
    {
        $project = MediaProject::factory()->create(['metadata' => ['duration' => $duration, 'width' => 320, 'height' => 240, 'aspect' => '4:3', 'audio' => true]]);

        return MediaRun::factory()->for($project, 'project')->create(['phase' => $phase, 'status' => 'queued', 'artifacts' => $artifacts,
            'settings' => [...MediaSettings::DEFAULTS, ...$settings], 'lines' => [['index' => 0, 'start' => 0, 'end' => 1, 'text' => 'Hi']]]);
    }

    public function test_the_single_layout_keeps_every_job_on_the_media_queue_exactly_as_before(): void
    {
        $run = $this->makeRun(['mode' => 'dub']);
        $job = new ProcessMediaRun($run->id);
        $this->assertSame([null, 'media', $run->id], [$job->lane, $job->queue, $job->uniqueId()]);
        $this->assertSame('media', (new PrepareMediaPreview((string) Str::uuid()))->queue);
        $this->assertSame('media', (new RunMediaCleanup($run->id))->queue);
    }

    public function test_the_split_layout_sends_gemini_work_to_the_ai_queue_and_rendering_to_the_cpu_queues(): void
    {
        config(['media.queue_layout' => 'split']);
        $queue = fn (MediaRun $run): string => (new ProcessMediaRun($run->id))->queue;

        $this->assertSame('media-ai', $queue($this->makeRun(['mode' => 'dub'], 'analysis')));
        $this->assertSame('media-ai', $queue($this->makeRun(['mode' => 'dub'])), 'Voices are made on an AI worker first.');
        $this->assertSame('media-ai', $queue($this->makeRun(['output' => 'srt'])), 'A subtitle file needs no render worker.');
        $this->assertSame('media-cpu-short', $queue($this->makeRun(['mode' => 'subs'])));
        $this->assertSame('media-cpu-long', $queue($this->makeRun(['mode' => 'subs'], duration: 175)));
        $this->assertSame('media-cpu-short', $queue($this->makeRun(['workflow' => 'shorts'], duration: 120)));

        $voiced = $this->makeRun(['mode' => 'dub'], duration: 300);
        $voiced->forceFill(['artifacts' => ['voices_ready' => MediaQueues::voiceSignature($voiced)]])->save();
        $this->assertSame('media-cpu-long', $queue($voiced->fresh()));
        $voiced->forceFill(['lines' => [['index' => 0, 'start' => 0, 'end' => 1, 'text' => 'Changed']]])->save();
        $this->assertSame('media-ai', $queue($voiced->fresh()), 'A changed script is voiced again first.');

        $this->assertSame('media-ai', (new PrepareMediaPreview((string) Str::uuid()))->queue);
        $this->assertSame('media-ai', (new RunMediaCleanup($voiced->id))->queue);
    }

    public function test_a_run_waiting_for_the_render_worker_sees_its_place_with_short_videos_first(): void
    {
        config(['media.queue_layout' => 'split']);
        MediaWorker::create(['id' => (string) Str::uuid(), 'name' => 'CPU Worker', 'queues' => ['media-cpu-short', 'media-cpu-long'], 'capacity' => 1, 'heartbeat_at' => now()]);
        $push = fn (string $queue, string $runId, bool $running = false) => DB::table('jobs')->insert(['queue' => $queue, 'payload' => json_encode(['runId' => $runId]),
            'attempts' => 0, 'reserved_at' => $running ? now()->timestamp : null, 'available_at' => now()->timestamp, 'created_at' => now()->timestamp]);
        $push('media-cpu-long', (string) Str::uuid(), true);
        $long = $this->makeRun(['mode' => 'subs'], duration: 300);
        $push('media-cpu-long', $long->id);
        $short = $this->makeRun(['mode' => 'subs']);
        $push('media-cpu-short', $short->id);

        $estimate = app(QueueEstimate::class);
        $this->assertSame(1, $estimate->for($short)['position'], 'A short video is rendered before a longer one that waited first.');
        $this->assertSame(2, $estimate->for($long)['position']);
        $this->assertSame((int) ceil(2 * $estimate->averageMinutes()), $estimate->for($long)['minutes']);
    }
}
