<?php

namespace Tests\Feature;

use App\Models\MediaProject;
use App\Models\MediaRun;
use App\Services\Media\EarlySeparation;
use App\Services\Media\MediaBackground;
use App\Services\Media\MediaRuntime;
use App\Support\MediaSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EarlySeparationTest extends TestCase
{
    use RefreshDatabase;

    private \ArrayObject $launched;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('r2');
        if (! app(MediaRuntime::class)->available()) {
            $this->markTestSkipped('FFmpeg is required.');
        }
        config(['media.early_separation' => true]);
        $this->launched = new \ArrayObject;
        $this->app->instance(EarlySeparation::class, new class($this->launched) extends EarlySeparation
        {
            public function __construct(private \ArrayObject $launched) {}

            protected function launch(string $projectId): void
            {
                $this->launched->append($projectId);
            }
        });
    }

    public function test_it_starts_only_for_whole_source_dubs_that_keep_the_background(): void
    {
        $project = $this->fixture();
        $early = app(EarlySeparation::class);

        $early->start($this->review($project));
        $this->assertSame([$project->id], $this->launched->getArrayCopy(), 'Translate dub with background: starts.');

        $this->launched->exchangeArray([]);
        $early->start($this->review($project, ['settings' => ['workflow' => 'movie']]));
        $early->start($this->review($project, ['settings' => ['keep_background' => false]]));
        $early->start($this->review($project, ['settings' => ['mode' => 'subs']]));
        $early->start($this->review($project, ['settings' => ['output' => 'srt']]));
        $early->start($this->review($project, ['settings' => ['output' => 'mp3', 'audio_track' => 'narration']]));
        $early->start($this->review($project, ['status' => 'rendering']));
        $this->assertSame([], $this->launched->getArrayCopy(), 'Movie ranges depend on the script; the others need no background.');

        Cache::put(EarlySeparation::beatKey($project->id), ['at' => time(), 'percent' => 10], 60);
        $early->start($this->review($project));
        $this->assertSame([], $this->launched->getArrayCopy(), 'Already running for this project.');
        Cache::forget(EarlySeparation::beatKey($project->id));

        config(['media.early_separation' => false]);
        $early->start($this->review($project));
        $this->assertSame([], $this->launched->getArrayCopy(), 'The server switch turns it off.');
    }

    public function test_generate_reuses_the_early_file_without_separating_again(): void
    {
        $project = $this->fixture();
        $this->assertSame('done', app(EarlySeparation::class)->run($project->id));
        $this->assertCount(2, file(Storage::disk('local')->path('calls.log')), '80 seconds = two one-minute chunks.');
        $this->assertNull(EarlySeparation::status($project->id), 'Heartbeat removed when finished.');

        // What Generate asks for on Translate / Existing Recap: the whole source.
        $ranges = MediaBackground::plan([['start' => 5, 'end' => 9]], 80, false);
        $file = app(MediaBackground::class)->obtain($project, fn (): bool => false, $ranges);
        $this->assertEqualsWithDelta(80, (float) app(MediaRuntime::class)->probe($file)['format']['duration'], 0.05);
        $this->assertCount(2, file(Storage::disk('local')->path('calls.log')), 'No second separation at Generate.');
    }

    public function test_generate_waits_for_a_running_early_separation_and_shows_its_progress(): void
    {
        $project = $this->fixture();
        $lock = Cache::lock('media-background:'.$project->id, 1800);
        $this->assertTrue($lock->get());
        Cache::put(EarlySeparation::beatKey($project->id), ['at' => time(), 'percent' => 40], now()->addDay());
        $checks = 0;
        $progress = [];
        $file = app(MediaBackground::class)->obtain($project, function () use (&$checks, $lock, $project): bool {
            // The early process finishes after a while: it lets go of the project.
            if (++$checks === 3) {
                Cache::forget(EarlySeparation::beatKey($project->id));
                $lock->release();
            }

            return false;
        }, null, function (int $value) use (&$progress): void {
            $progress[] = $value;
        });
        $this->assertGreaterThanOrEqual(3, $checks);
        $this->assertSame(40, $progress[0], 'The early progress is shown while waiting.');
        $this->assertFileExists($file);
    }

    public function test_a_dead_early_process_does_not_block_generate(): void
    {
        $project = $this->fixture();
        $this->assertTrue(Cache::lock('media-background:'.$project->id, 1800)->get());
        Cache::put(EarlySeparation::beatKey($project->id), ['at' => time() - EarlySeparation::STALE_SECONDS - 5, 'percent' => 30], now()->addDay());
        $started = microtime(true);
        $file = app(MediaBackground::class)->obtain($project, fn (): bool => false);
        $this->assertLessThan(5, microtime(true) - $started);
        $this->assertFileExists($file);
        $this->assertNull(EarlySeparation::status($project->id));
    }

    public function test_one_early_separation_at_a_time_and_a_deleted_project_is_skipped(): void
    {
        $project = $this->fixture();
        Cache::put('media-early-separation-slot', 'other', 60);
        $this->assertSame('busy', app(EarlySeparation::class)->run($project->id));
        $this->assertFileDoesNotExist(Storage::disk('local')->path('calls.log'));
        $this->assertSame('other', Cache::get('media-early-separation-slot'), 'Another project\'s slot is left alone.');
        $this->assertSame('stopped', app(EarlySeparation::class)->run('00000000-0000-0000-0000-000000000000'));
    }

    private function review(MediaProject $project, array $overrides = []): MediaRun
    {
        return MediaRun::factory()->create([
            'media_project_id' => $project->id, 'status' => $overrides['status'] ?? 'awaiting_review',
            'settings' => [...MediaSettings::DEFAULTS, 'mode' => 'dub', 'output' => 'burn', 'keep_background' => true, ...($overrides['settings'] ?? [])],
        ]);
    }

    private function fixture(): MediaProject
    {
        $project = MediaProject::factory()->create(['storage_disk' => 'local', 'metadata' => ['duration' => 80, 'width' => 160, 'height' => 120, 'audio' => true]]);
        $local = Storage::disk('local');
        $local->makeDirectory(dirname($project->source_path));
        app(MediaRuntime::class)->execute('ffmpeg', ['-v', 'error', '-y', '-f', 'lavfi', '-i', 'aevalsrc=0.1*sin(2*PI*220*t):s=44100:d=80', '-ac', '2', '-f', 'wav', $local->path($project->source_path)]);
        $script = $local->path('engine.php');
        file_put_contents($script, '<?php file_put_contents($argv[3],filesize($argv[1]).PHP_EOL,FILE_APPEND); copy($argv[1],$argv[2]);');
        config(['media.separation_command' => json_encode([PHP_BINARY, $script, '{input}', '{output}', $local->path('calls.log')])]);

        return $project;
    }
}
