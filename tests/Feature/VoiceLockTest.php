<?php

namespace Tests\Feature;

use App\Models\MediaProject;
use App\Models\MediaRun;
use App\Models\User;
use App\Services\Media\GeminiClient;
use App\Services\Media\MediaRuntime;
use App\Services\Media\MediaVoices;
use App\Services\Media\VoiceDirection;
use App\Support\MediaSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class VoiceLockTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_projects_use_zatlan_voice_and_saved_projects_keep_their_prompt(): void
    {
        $user = User::factory()->create();
        $settings = MediaSettings::defaults($user->id);
        $this->assertSame(VoiceDirection::ENGINE, $settings['voice_engine']);
        $this->assertContains($settings['voice'], ['Orus', 'Sulafat']);
        $this->assertSame([1.0, 0.0], [$settings['speech_rate'], $settings['voice_pitch']]);

        // One short direction for every scene: the same text whatever scene it is sent with.
        $style = VoiceDirection::style($settings);
        $this->assertStringContainsString('one narrator of a whole video', $style);
        $this->assertStringContainsString('do not read it like an opening or an ending', $style);
        $this->assertStringNotContainsString('Recap Classic', $style);

        // ZATLAN Voice ignores pitch and speed changes and maps older narrators to the same gender.
        $zatlan = MediaSettings::normalize(['voice_engine' => 3, 'voice' => 'Charon', 'speech_rate' => 1.6, 'voice_pitch' => 3]);
        $this->assertSame(['Orus', 1.0, 0.0], [$zatlan['voice'], $zatlan['speech_rate'], $zatlan['voice_pitch']]);
        $this->assertSame('Sulafat', MediaSettings::normalize(['voice_engine' => 3, 'voice' => 'Kore'])['voice']);

        // Voice Lock projects keep their style prompt and named voice.
        $lock = MediaSettings::normalize(['voice_engine' => 2, 'voice' => 'Kore', 'voice_delivery' => 'recap']);
        $this->assertSame('Kore', $lock['voice']);
        $this->assertStringContainsString('Recap Classic', VoiceDirection::style($lock));

        // A project saved before Voice Lock (no engine stored) keeps its original prompt and cache.
        $old = MediaSettings::normalize(['voice_delivery' => 'calm', 'voice_style' => 'Slow']);
        $this->assertSame(1, $old['voice_engine']);
        $this->assertSame('Slow Delivery: calm. Pronunciation: []', VoiceDirection::style($old));
    }

    public function test_retake_changes_only_the_chosen_scene_and_asks_for_a_new_voice_file(): void
    {
        $lines = [
            ['index' => 0, 'start' => 1, 'end' => 3, 'source_text' => 'One.', 'text' => 'First scene.', 'included' => true, 'locked' => false, 'note' => ''],
            ['index' => 1, 'start' => 3, 'end' => 5, 'source_text' => 'Two.', 'text' => 'Second scene.', 'included' => true, 'locked' => false, 'note' => ''],
        ];
        $project = MediaProject::factory()->create(['status' => 'awaiting_review', 'metadata' => ['duration' => 60, 'audio' => true],
            'settings' => MediaSettings::normalize(['workflow' => 'translate', 'mode' => 'dub', 'voice_engine' => 2]), 'lines' => $lines]);
        $run = MediaRun::factory()->create(['media_project_id' => $project->id, 'status' => 'awaiting_review', 'settings' => $project->settings, 'lines' => $lines]);
        $project->update(['active_run_id' => $run->id]);
        $this->actingAs($project->user);

        $this->postJson('/media/projects/'.$project->id.'/retake', ['revision' => str_repeat('0', 64), 'index' => 1])->assertUnprocessable();
        $this->postJson('/media/projects/'.$project->id.'/retake', ['revision' => hash('sha256', json_encode($project->lines)), 'index' => 1])->assertOk();
        $project->refresh();
        $this->assertSame([null, 1], [$project->lines[0]['voice_take'] ?? null, $project->lines[1]['voice_take']]);
        $this->assertSame(1, $run->fresh()->lines[1]['voice_take']);

        // The retaken scene asks the voice again; the untouched scene is served from its saved file.
        $runtime = app(MediaRuntime::class);
        $calls = [];
        $gemini = $this->mock(GeminiClient::class);
        $gemini->shouldReceive('speech')->andReturnUsing(function (string $text, string $voice, string $style, string $file) use ($runtime, &$calls): void {
            $calls[] = $text;
            $runtime->execute('ffmpeg', ['-nostdin', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=24000', '-t', '1', '-ac', '1', '-f', 'wav', $file]);
        });
        $voices = app(MediaVoices::class);
        $settings = $project->settings;
        $first = $voices->line($project, $lines[1], $settings, fn () => false);
        $again = $voices->line($project, $lines[1], $settings, fn () => false);
        $retaken = $voices->line($project, $project->lines[1], $settings, fn () => false);
        $this->assertSame($first['relative'], $again['relative']);
        $this->assertNotSame($first['relative'], $retaken['relative']);
        $this->assertCount(2, $calls);

        // Retake needs the scene to be in the video and the project to be open for review.
        $this->postJson('/media/projects/'.$project->id.'/retake', ['revision' => hash('sha256', json_encode($project->lines)), 'index' => 9])->assertUnprocessable();
        $project->update(['status' => 'completed']);
        $this->postJson('/media/projects/'.$project->id.'/retake', ['revision' => hash('sha256', json_encode($project->lines)), 'index' => 0])->assertConflict();
    }

    public function test_every_take_is_levelled_to_the_same_loudness(): void
    {
        $runtime = app(MediaRuntime::class);
        $voices = app(MediaVoices::class);
        Storage::disk('local')->makeDirectory('voice-lock-test');
        $directory = Storage::disk('local')->path('voice-lock-test');
        $measured = [];
        foreach (['quiet' => 0.6, 'loud' => 6.0] as $name => $volume) {
            $source = $directory.'/'.$name.'.wav';
            $runtime->execute('ffmpeg', ['-nostdin', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'sine=frequency=330:sample_rate=24000', '-t', '2', '-af', 'volume='.$volume, '-ac', '1', $source]);
            foreach (VoiceDirection::POLISH as $polish) {
                $prepared = $voices->prepareScene(['path' => $source], MediaSettings::normalize(['voice_polish' => $polish]), $directory, fn () => false);
                $runtime->execute('ffmpeg', ['-nostdin', '-v', 'error', '-y', '-i', $prepared['path'], '-af', 'ebur128=metadata=1,ametadata=mode=print:key=lavfi.r128.I:file=check.txt', '-f', 'null', '-'], directory: $directory);
                preg_match_all('/lavfi\.r128\.I=(-?[0-9.]+)/', (string) file_get_contents($directory.'/check.txt'), $matches);
                $measured[$polish][$name] = (float) end($matches[1]);
                $this->assertEqualsWithDelta(2.0, $prepared['raw_duration'], 0.1);
            }
        }
        foreach ($measured as $polish => $levels) {
            $this->assertEqualsWithDelta($levels['quiet'], $levels['loud'], 1.0, $polish.' takes differ in loudness');
            $this->assertEqualsWithDelta(VoiceDirection::TARGET_LUFS, $levels['loud'], 1.5, $polish.' misses the target loudness');
        }
        Storage::disk('local')->deleteDirectory('voice-lock-test');
    }
}
