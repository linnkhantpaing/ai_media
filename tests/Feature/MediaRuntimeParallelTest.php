<?php

namespace Tests\Feature;

use App\Exceptions\MediaFailure;
use App\Services\Media\MediaRuntime;
use Tests\TestCase;

class MediaRuntimeParallelTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        if (! app(MediaRuntime::class)->available()) {
            $this->markTestSkipped('FFmpeg is required.');
        }
        $this->directory = sys_get_temp_dir().'/zatlan-parallel-'.bin2hex(random_bytes(4));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory.'/*') ?: []);
        rmdir($this->directory);
        parent::tearDown();
    }

    private function tone(int $index): array
    {
        return ['-nostdin', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'sine=frequency='.(200 + $index * 50).':duration=0.5', '-c:a', 'pcm_s16le', $this->directory.'/clip-'.$index.'.wav'];
    }

    public function test_all_commands_run_and_each_is_reported_once_with_the_same_result_as_one_by_one(): void
    {
        $commands = array_map(fn (int $i): array => $this->tone($i), range(0, 4));
        $finished = [];
        app(MediaRuntime::class)->executeAll('ffmpeg', $commands, 2, finished: function (int $key) use (&$finished): void {
            $finished[] = $key;
        });
        sort($finished);
        $this->assertSame([0, 1, 2, 3, 4], $finished);
        $parallel = array_map(fn (int $i): string => hash_file('sha256', $this->directory.'/clip-'.$i.'.wav'), range(0, 4));

        app(MediaRuntime::class)->executeAll('ffmpeg', $commands, 1);
        $this->assertSame($parallel, array_map(fn (int $i): string => hash_file('sha256', $this->directory.'/clip-'.$i.'.wav'), range(0, 4)));
    }

    public function test_a_failing_command_stops_the_batch_as_invalid_media(): void
    {
        $commands = [$this->tone(0), ['-nostdin', '-v', 'error', '-y', '-i', $this->directory.'/missing.wav', $this->directory.'/out.wav'], $this->tone(2)];
        try {
            app(MediaRuntime::class)->executeAll('ffmpeg', $commands, 2);
            $this->fail('A failed encode must not be ignored.');
        } catch (MediaFailure $failure) {
            $this->assertSame('invalid_media', $failure->reason);
        }
    }

    public function test_cancellation_stops_the_batch(): void
    {
        $commands = array_map(fn (int $i): array => $this->tone($i), range(0, 5));
        $finished = 0;
        try {
            app(MediaRuntime::class)->executeAll('ffmpeg', $commands, 1, cancelled: function () use (&$finished): bool {
                return $finished > 0;
            }, finished: function () use (&$finished): void {
                $finished++;
            });
            $this->fail('Cancellation must be respected.');
        } catch (MediaFailure $failure) {
            $this->assertSame('cancelled', $failure->reason);
        }
        $this->assertLessThan(6, $finished);
    }
}
