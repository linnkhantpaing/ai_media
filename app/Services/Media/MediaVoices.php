<?php

namespace App\Services\Media;

use App\Exceptions\MediaFailure;
use App\Models\MediaProject;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class MediaVoices
{
    /**
     * Most a voice is ever time-stretched by the computer (either way). Stretching changes the voice's
     * colour, so anything more is done by the narrator (a faster take) or by shorter wording.
     */
    public const MAX_ADJUST = 0.04;

    /** A planned recap scene may run at most this much longer than its voice (a short natural pause). */
    public const MIN_FILL = 0.92;

    private ?bool $rubberband = null;

    private ?bool $deesser = null;

    public function __construct(private MediaRuntime $runtime, private GeminiClient $gemini, private MediaStorage $storage) {}

    public static function filter(array $settings): string
    {
        $pitch = pow(2, (float) ($settings['voice_pitch'] ?? 0) / 12);
        $rate = (float) $settings['speech_rate'] / $pitch;

        $filters = [];
        while ($rate < 0.5) {
            $filters[] = 'atempo=0.5';
            $rate /= 0.5;
        }
        while ($rate > 2) {
            $filters[] = 'atempo=2';
            $rate /= 2;
        }
        $filters[] = 'atempo='.$rate;

        return 'aresample=48000,asetrate='.(48000 * $pitch).',aresample=48000,'.implode(',', $filters);
    }

    /**
     * Remove only synthesis edge silence (all pauses inside the narration stay), shape the tone with
     * the chosen polish and level every take to the same loudness, so scenes sound like one session.
     */
    public function prepareScene(array $voice, array $settings, string $directory, callable $cancelled): array
    {
        if ($cancelled()) {
            throw new MediaFailure('cancelled');
        }
        $zatlan = VoiceDirection::engine($settings) === VoiceDirection::ENGINE;
        $polish = $zatlan ? 'clean' : (in_array($settings['voice_polish'] ?? 'broadcast', VoiceDirection::POLISH, true) ? $settings['voice_polish'] ?? 'broadcast' : 'broadcast');
        $units = $zatlan && ($settings['narration_lang'] ?? 'my') === 'my' ? (int) ($voice['units'] ?? 0) : 0;
        $target = self::pace() * max(1.0, (float) ($voice['pace_hint'] ?? 1.0));
        $signature = hash('sha256', 'scene-master-v1:'.$polish.':'.hash_file('sha256', $voice['path']).($zatlan ? ':pace-v3:'.$units.':'.$target : ''));
        $file = $directory.'/voice-edges-'.$signature.'.wav';
        if (! is_file($file)) {
            // Two jobs (or two voice helpers) can prepare the same scene at once, e.g. a cancelled run
            // still stopping while the next one starts. One makes it while the other waits; each uses
            // its own temporary files, so neither can cut the other's file short.
            $make = function () use ($file, $voice, $polish, $units, $target, $signature, $directory, $cancelled): void {
                if (is_file($file)) {
                    return;
                }
                $token = bin2hex(random_bytes(6));
                $partial = $file.'.'.$token.'.partial';
                $trim = 'silenceremove=start_periods=1:start_duration=0.015:start_threshold=-55dB:start_silence=0.01:window=0.01';
                $this->deesser ??= str_contains($this->runtime->execute('ffmpeg', ['-hide_banner', '-filters']), ' deesser ');
                $shaped = $file.'.'.$token.'.shaped.wav';
                $measure = 'voice-loudness-'.$signature.'-'.$token.'.txt';
                try {
                    $this->runtime->execute('ffmpeg', [
                        '-nostdin', '-v', 'error', '-y', '-i', $voice['path'],
                        '-af', $trim.',areverse,'.$trim.',areverse,asetpts=PTS-STARTPTS,aresample=48000,'.VoiceDirection::polishChain($polish, $this->deesser),
                        '-ar', '48000', '-ac', '2', '-c:a', 'pcm_s16le', '-f', 'wav', $shaped,
                    ], timeout: 90, cancelled: $cancelled);
                    $probe = $this->runtime->probe($shaped);
                    if ((float) ($probe['format']['duration'] ?? 0) <= 0.02) {
                        throw new MediaFailure('provider_response_invalid');
                    }
                    $gain = $this->levelGain($shaped, $measure, $directory, $cancelled);
                    // Pace lock: every scene is brought to the same speaking pace (pitch kept), so scenes
                    // never sound faster or slower than each other. Only small corrections are applied.
                    $tempo = $units >= 6 ? self::paceFactor($units, (float) ($probe['format']['duration'] ?? 0), $target) : 1.0;
                    $this->runtime->execute('ffmpeg', [
                        '-nostdin', '-v', 'error', '-y', '-i', $shaped,
                        '-af', ($tempo !== 1.0 ? $this->tempo($tempo).',' : '').'volume='.$gain.'dB,alimiter=limit=0.89:level=false',
                        '-ar', '48000', '-ac', '2', '-c:a', 'pcm_s16le', '-f', 'wav', $partial,
                    ], timeout: 90, cancelled: $cancelled);
                    rename($partial, $file);
                } finally {
                    foreach ([$partial, $shaped, $directory.'/'.$measure] as $temporary) {
                        if (is_file($temporary)) {
                            unlink($temporary);
                        }
                    }
                }
            };
            try {
                Cache::lock('media-scene:'.$signature, 180)->block((int) config('media.scene_lock_wait', 60), $make);
            } catch (LockTimeoutException) {
                // The holder was stopped part-way (its lock outlives it). Own temporary files and a
                // final rename keep this safe without the lock, so the run never fails on the wait.
                $make();
            }
        }
        $duration = (float) ($this->runtime->probe($file)['format']['duration'] ?? 0);
        if ($duration <= 0.02) {
            throw new MediaFailure('provider_response_invalid');
        }

        return ['path' => $file, 'raw_duration' => $duration, 'duration' => $duration / $settings['speech_rate']];
    }

    /**
     * Gain (dB) that brings a take to the target integrated loudness. Very short or quiet takes
     * are clamped so a near-silent clip is never boosted into noise.
     */
    private function levelGain(string $file, string $measure, string $directory, callable $cancelled): float
    {
        $this->runtime->execute('ffmpeg', [
            '-nostdin', '-v', 'error', '-y', '-i', $file,
            '-af', 'ebur128=metadata=1,ametadata=mode=print:key=lavfi.r128.I:file='.$measure, '-f', 'null', '-',
        ], directory: $directory, timeout: 90, cancelled: $cancelled);
        $text = is_file($directory.'/'.$measure) ? (string) file_get_contents($directory.'/'.$measure) : '';
        if (! preg_match_all('/lavfi\.r128\.I=(-?[0-9.]+)/', $text, $matches) || $matches[1] === []) {
            return 0.0;
        }
        $loudness = (float) end($matches[1]);
        if ($loudness <= -60) {
            return 0.0;
        }

        return round(max(-15.0, min(20.0, VoiceDirection::TARGET_LUFS - $loudness)), 2);
    }

    /** ZATLAN Voice target pace (spoken syllables per second). */
    public static function pace(): float
    {
        // Each speech model has its own natural pace; a measured value replaces the default.
        $measured = (array) config('media.narration_pace_models', []);
        $model = $measured === [] ? '' : (string) (app(ProviderSettings::class)->resolved()['speech_model'] ?? '');

        return (float) ($measured[$model] ?? config('media.narration_pace', 5.1));
    }

    /**
     * Tempo that nudges a take toward the target pace, never more than MAX_ADJUST (inaudible): the
     * narrator's own pace is trusted, and small differences between lines are natural.
     */
    public static function paceFactor(int $units, float $seconds, ?float $target = null): float
    {
        if ($units <= 0 || $seconds <= 0.2) {
            return 1.0;
        }
        $factor = max(1 - self::MAX_ADJUST, min(1 + self::MAX_ADJUST, ($target ?? self::pace()) / ($units / $seconds)));

        return abs($factor - 1) < 0.01 ? 1.0 : round($factor, 4);
    }

    private function tempo(float $factor): string
    {
        $this->rubberband ??= str_contains($this->runtime->execute('ffmpeg', ['-hide_banner', '-filters']), 'rubberband');

        return $this->rubberband ? 'rubberband=tempo='.$factor.':pitch=1:formant=preserved' : 'atempo='.$factor;
    }

    /**
     * Plays a voice at the chosen speaking speed with pitch-preserving tempo. A voice shorter than its
     * scene is never stretched to fill it (a drawn-out sentence sounds unnatural); the rest of the scene
     * stays quiet. Fit-to-target recaps keep their exact planned timing.
     */
    public function sceneFilter(float $voiceDuration, float $sceneDuration, array $settings): string
    {
        $this->rubberband ??= str_contains($this->runtime->execute('ffmpeg', ['-hide_banner', '-filters']), 'rubberband');
        $rate = $voiceDuration / $sceneDuration;
        if (MediaNarrationFit::enabled($settings)) {
            if (abs($rate / $settings['speech_rate'] - 1) > MediaNarrationFit::TOLERANCE + 0.001) {
                throw new MediaFailure('narration_timing_mismatch');
            }
        } else {
            $rate = max($rate, (float) $settings['speech_rate']);
        }
        if ($this->rubberband && $rate >= 0.01 && $rate <= 100) {
            $pitch = pow(2, (float) ($settings['voice_pitch'] ?? 0) / 12);

            return 'aresample=48000,rubberband=tempo='.$rate.':pitch='.$pitch.':formant=preserved';
        }

        return self::filter([...$settings, 'speech_rate' => $rate]);
    }

    public function line(MediaProject $project, array $line, array $settings, callable $cancelled): array
    {
        [$relative, $hash, $spoken, $zatlan, $hint] = $this->locate($project, $line, $settings);

        return Cache::lock('media-voice:'.$hash.':'.$project->id, 300)->block(10, function () use ($project, $spoken, $settings, $cancelled, $relative, $zatlan, $hint): array {
            $local = Storage::disk('local');
            $file = $local->path($relative);
            $local->makeDirectory(dirname($relative));
            if (! is_file($file) || filesize($file) < 44) {
                try {
                    $this->storage->materialize($project, $relative);
                } catch (MediaFailure) {
                    $this->synthesize($spoken, $settings, $file.'.partial', $hint);
                    if ($cancelled()) {
                        if (is_file($file.'.partial')) {
                            unlink($file.'.partial');
                        }throw new MediaFailure('cancelled');
                    }
                    $this->runtime->probe($file.'.partial');
                    rename($file.'.partial', $file);
                }
            }
            $probe = $this->runtime->probe($file);
            $duration = (float) ($probe['format']['duration'] ?? 0) / $settings['speech_rate'];
            if ($duration <= 0 || $duration > 120) {
                throw new MediaFailure('provider_response_invalid');
            }
            $published = DB::table('media_files')->where('media_project_id', $project->id)->where('disk', $project->storage_disk)->where('path', $relative)->where('state', 'active')->whereNotNull('verified_at')->where('bytes', filesize($file))->exists();
            if (! $published) {
                $this->storage->publish($project, $relative, 'audio/wav');
            }

            return ['path' => $file, 'relative' => $relative, 'duration' => $duration, 'units' => $zatlan ? SpokenText::syllables($spoken) : 0, 'pace_hint' => $hint];
        });
    }

    /** This line's voice file is already on this server (line() would not ask the speech model). */
    public function cached(MediaProject $project, array $line, array $settings): bool
    {
        $file = Storage::disk('local')->path($this->locate($project, $line, $settings)[0]);

        return is_file($file) && filesize($file) >= 44;
    }

    /**
     * Where a line's voice is kept: the cache file (an older file name when one exists), its hash,
     * the text the narrator speaks, whether it is ZATLAN Voice, and the pace hint.
     *
     * @return array{0: string, 1: string, 2: string, 3: bool, 4: float}
     */
    private function locate(MediaProject $project, array $line, array $settings): array
    {
        $engine = VoiceDirection::engine($settings);
        $zatlan = $engine === VoiceDirection::ENGINE;
        $language = $settings['narration_lang'] ?? 'my';
        // ZATLAN Voice speaks a prepared copy of the line (numbers as words, no symbols); subtitles keep the script.
        $spoken = $zatlan ? SpokenText::prepare((string) $line['text'], $language) : (string) $line['text'];
        $identity = [$language, $settings['voice_delivery'] ?? 'natural', $settings['name_dictionary'] ?? [], $line['text'], $settings['voice'], $settings['voice_style'], app(ProviderSettings::class)->resolved()['speech_model']];
        if ($zatlan) {
            $identity = [$language, $spoken, $settings['voice'], $settings['voice_style'] ?? '', $settings['name_dictionary'] ?? [], app(ProviderSettings::class)->resolved()['speech_model'], 'zatlan-voice-v3'];
        }
        $legacy = $engine < VoiceDirection::LOCK;
        if ($engine === VoiceDirection::LOCK) {
            $identity[] = 'voice-lock-v1';
        }
        // A retake asks for a new performance of the same text: only that scene gets a new file.
        $take = max(0, (int) ($line['voice_take'] ?? 0));
        if ($take > 0) {
            $identity[] = 'take:'.$take;
        }
        // Dubbing may ask the narrator to say a tight line a little faster (a real faster take, same voice).
        $hint = $zatlan ? max(1.0, min(1.35, round((float) ($line['voice_pace_hint'] ?? 1.0), 2))) : 1.0;
        if ($hint > 1.0) {
            $identity[] = 'pace-hint:'.$hint;
        }
        $hash = hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
        $relative = 'media/'.$project->id.'/voices/'.$hash.'.wav';

        /** Older cache keys included a rate that is applied locally, not sent to TTS. */
        foreach ($legacy && $take === 0 ? array_unique([$settings['speech_rate'], ...array_map(fn (int $step): float => $step / 100, range(50, 200, 5))]) : [] as $rate) {
            $legacy = [...array_slice($identity, 0, 6), $rate, $identity[6]];
            $old = 'media/'.$project->id.'/voices/'.hash('sha256', json_encode($legacy, JSON_THROW_ON_ERROR)).'.wav';
            $oldFile = Storage::disk('local')->path($old);
            if (is_file($oldFile) && filesize($oldFile) >= 44) {
                $relative = $old;
                break;
            }
        }

        return [$relative, $hash, $spoken, $zatlan, $hint];
    }

    /**
     * One take from the speech model. A ZATLAN Voice take whose pace is far from normal has usually
     * skipped or repeated words, so it is retaken once and the closer of the two is kept.
     */
    private function synthesize(string $text, array $settings, string $destination, float $hint = 1.0): void
    {
        $language = $settings['narration_lang'] ?? 'my';
        $style = VoiceDirection::style($settings).VoiceDirection::faster($hint);
        $this->gemini->speech($text, $settings['voice'], $style, $destination, $language);
        $units = SpokenText::syllables($text);
        if (VoiceDirection::engine($settings) !== VoiceDirection::ENGINE || $language !== 'my' || $units < 8) {
            return;
        }
        $miss = fn (string $file): float => abs(log(max(0.01, $units / max(0.1, (float) ($this->runtime->probe($file)['format']['duration'] ?? 0))) / (self::pace() * $hint)));
        $first = $miss($destination);
        if ($first <= log(1.6)) {
            return;
        }
        $retake = $destination.'.retake.wav';
        try {
            $this->gemini->speech($text, $settings['voice'], $style, $retake, $language);
            if ($miss($retake) < $first) {
                rename($retake, $destination);
            }
        } catch (MediaFailure) {
            // Keep the first take; a provider wait or error must not lose usable audio.
        } finally {
            if (is_file($retake)) {
                unlink($retake);
            }
        }
    }
}
