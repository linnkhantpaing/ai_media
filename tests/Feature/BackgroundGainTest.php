<?php

namespace Tests\Feature;

use App\Services\Media\MediaBackground;
use App\Services\Media\MediaRuntime;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BackgroundGainTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        if (! app(MediaRuntime::class)->available()) {
            $this->markTestSkipped('FFmpeg is required.');
        }
    }

    private function tone(string $name, float $amplitude): string
    {
        $path = Storage::disk('local')->path($name);
        app(MediaRuntime::class)->execute('ffmpeg', ['-v', 'error', '-y', '-f', 'lavfi', '-i', 'aevalsrc='.$amplitude.'*sin(2*PI*220*t):s=48000:d=6', '-ac', '2', $path]);

        return $path;
    }

    public function test_quiet_and_loud_music_both_sit_about_ten_db_under_the_narration(): void
    {
        $background = app(MediaBackground::class);
        foreach (['quiet.wav' => 0.01, 'loud.wav' => 0.5] as $name => $amplitude) {
            $file = $this->tone($name, $amplitude);
            $gain = $background->gain($file, MediaBackground::DEFAULT_VOLUME);
            $mixed = Storage::disk('local')->path('mixed-'.$name);
            app(MediaRuntime::class)->execute('ffmpeg', ['-v', 'error', '-y', '-i', $file, '-af', 'volume='.$gain, $mixed]);
            $measure = 'measure-'.$name.'.txt';
            app(MediaRuntime::class)->execute('ffmpeg', ['-v', 'error', '-y', '-i', $mixed, '-af', 'ebur128=metadata=1,ametadata=mode=print:key=lavfi.r128.I:file='.$measure, '-f', 'null', '-'], directory: dirname($mixed));
            preg_match_all('/lavfi\.r128\.I=(-?[0-9.]+)/', (string) file_get_contents(dirname($mixed).'/'.$measure), $matches);
            $this->assertEqualsWithDelta(MediaBackground::BED_LUFS, (float) end($matches[1]), 1.5, $name.' must land on the background bed level');
        }
    }

    public function test_volume_slider_moves_the_bed_and_zero_or_silence_never_boosts(): void
    {
        $background = app(MediaBackground::class);
        $file = $this->tone('music.wav', 0.05);
        $default = $background->gain($file, MediaBackground::DEFAULT_VOLUME);
        $this->assertEqualsWithDelta($default * 2, $background->gain($file, MediaBackground::DEFAULT_VOLUME * 2), 0.01, 'Double the volume is +6 dB.');
        $this->assertSame(0.0, $background->gain($file, 0));
        $silent = $this->tone('silent.wav', 0);
        $this->assertSame(0.35, $background->gain($silent, 0.35), 'A silent background is never boosted into noise.');
    }
}
