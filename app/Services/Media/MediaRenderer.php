<?php

namespace App\Services\Media;

use App\Exceptions\MediaFailure;
use App\Models\CustomerPackageAssignment;
use App\Models\MediaRun;
use App\Models\UsageRecord;
use App\Services\Brand\BrandComposer;
use App\Services\PackageCatalog;
use App\Support\MediaSettings;
use App\Support\StudioTesting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class MediaRenderer
{
    public const AUDIO_REVISION = 'continuous-scene-audio-v3';

    /** Fast keep-background: how hard the original sound is lowered while the narrator speaks (tune by ear). */
    public const FAST_DUCK = 'sidechaincompress=threshold=0.02:ratio=10:attack=15:release=300';

    public function __construct(private MediaRuntime $runtime, private GeminiClient $gemini, private MediaStorage $storage) {}

    public function render(MediaRun $run, string $directory, callable $stage, callable $cancelled): array
    {
        $project = $run->project;
        $settings = self::capResolution(MediaSettings::normalize($run->settings), self::resolutionCap($run), $project->metadata);
        $lines = array_values(array_filter($run->lines ?? [], fn (array $line): bool => $line['included'] ?? true));
        if (! is_array($lines) || $lines === []) {
            throw new MediaFailure('invalid_script');
        }
        $source = $this->storage->materialize($project, $project->source_path);
        $base = 'media/'.$project->id.'/runs/'.$run->id.'/';
        $audioOnly = in_array($settings['output'], ['mp3', 'wav'], true);
        $background = null;
        $backgroundRanges = [];
        if ($settings['mode'] === 'dub' && $settings['output'] !== 'srt' && $settings['keep_background'] && (! $audioOnly || $settings['audio_track'] === 'mix')) {
            if (MediaSettings::fastBackground($settings)) {
                // Fast: the original sound itself is the background, lowered under the narration.
                $backgroundRanges = MediaBackground::plan($lines, (float) $project->metadata['duration'], false);
                $background = $this->originalAudio($source, $directory, $cancelled);
            } else {
                $stage('separate');
                $backgroundRanges = MediaBackground::plan($lines, (float) $project->metadata['duration'], $settings['workflow'] === 'movie');
                $background = app(MediaBackground::class)->obtain($project, $cancelled, $backgroundRanges, fn (int $percent) => $stage('separate', false, $percent));
                $stage('separate', true);
            }
        }
        if ($settings['mode'] === 'dub' && $settings['output'] !== 'srt') {
            $stage('voice');
            [$source, $lines] = $this->dub($run, $source, $directory, $cancelled, fn (int $percent) => $stage('voice', false, $percent), $background, $backgroundRanges,
                $background ? app(MediaBackground::class)->gain($background, (float) $settings['background_volume']) : 0.0);
            $stage('voice', true);
        }
        $stage('subtitles');
        $this->writeSubtitles($lines, $settings, $directory, (int) $project->metadata['width'], (int) $project->metadata['height']);
        $stage('subtitles', true);
        $renderDuration = $settings['mode'] === 'dub' ? (float) (collect($lines)->max('end') ?? 0) : (float) $project->metadata['duration'];
        $video = null;
        $audioOutput = null;
        $metadata = ['format' => 'srt', 'segments' => count($lines), 'bytes' => 0];
        if ($audioOnly) {
            $stage('render');
            $audioOutput = $base.'narration.'.$settings['output'];
            $args = ['-nostdin', '-v', 'error', '-y', '-i', $source, '-vn', '-ar', '48000', '-ac', '2'];
            array_push($args, ...($settings['output'] === 'mp3' ? ['-c:a', 'libmp3lame', '-b:a', '192k'] : ['-c:a', 'pcm_s16le']));
            array_push($args, '-map_metadata', '-1', $directory.'/narration.'.$settings['output']);
            $this->runtime->execute('ffmpeg', $args, directory: $directory, timeout: 180, cancelled: $cancelled, progress: fn (int $percent) => $stage('render', false, $percent), duration: $renderDuration);
            $stage('render', true);
        } elseif ($settings['output'] !== 'srt') {
            $stage('render');
            $target = $directory.'/recap.mp4';
            $watermark = self::watermarked($run);
            [$w, $h] = $this->dimensions($settings, $project->metadata);
            $brand = app(BrandComposer::class)->plan($run, $settings, $directory, $w, $h, $renderDuration, $this->brandLayout($settings, $h, $watermark));
            $audioChain = $settings['mode'] === 'subs' ? ($this->sourceAudioFilters($lines)[1] ?? null) : null;
            $inputs = ['-i', $source, ...($watermark ? ['-i', resource_path('brand/zatlan-logo.png')] : [])];
            array_push($inputs, ...$brand->inputs($watermark ? 2 : 1));
            // With an end card, the picture is also taken before the subtitles, as the card's background.
            $graph = $this->filters($settings, $project->metadata, $watermark, '[pictured]', $brand->hasOutro() ? '[cardbackdrop]' : null);
            if ($brand->shapesAudio()) {
                // Outro card and/or music: the sound is built in the graph too.
                $graph .= ';[0:a:0]'.($audioChain ?? 'anull').'[sound];'.$brand->finish('[pictured]', '[sound]', $renderDuration, $brand->hasOutro() ? '[cardbackdrop]' : null);
                $map = ['-map', '[v]', '-map', '[a]'];
            } else {
                $graph .= ';'.$brand->finishVideo('[pictured]');
                $map = ['-map', '[v]', '-map', '0:a:0', ...($audioChain !== null ? ['-af', $audioChain] : [])];
            }
            $this->runtime->execute('ffmpeg', [
                '-nostdin', '-v', 'error', '-y', ...$inputs,
                '-filter_complex', $graph,
                ...$map, '-c:v', 'libx264', '-preset', 'fast', '-crf', '21',
                '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-b:a', '192k', '-movflags', '+faststart',
                '-map_metadata', '-1', '-threads', '2', $target,
            ], directory: $directory, timeout: 1400, cancelled: $cancelled, progress: fn (int $percent) => $stage('render', false, $percent), duration: $renderDuration + $brand->extraSeconds());
            $video = $base.'recap.mp4';
            $stage('render', true);
        }
        $stage('verify');
        if (! is_file($directory.'/recap.srt') || (collect($lines)->contains(fn (array $line): bool => ! ($line['subtitle_hidden'] ?? false)) && filesize($directory.'/recap.srt') < 10)) {
            throw new MediaFailure('render_verification_failed');
        }
        if ($video) {
            $probe = $this->runtime->probe($directory.'/recap.mp4');
            $stream = collect($probe['streams'] ?? [])->firstWhere('codec_type', 'video');
            $audio = collect($probe['streams'] ?? [])->firstWhere('codec_type', 'audio');
            $duration = (float) ($probe['format']['duration'] ?? 0);
            if (! $stream || ! $audio || $duration <= 0 || filesize($directory.'/recap.mp4') < 100) {
                throw new MediaFailure('render_verification_failed');
            }
            $metadata = ['format' => 'mp4', 'width' => $stream['width'], 'height' => $stream['height'], 'duration' => $duration, 'bytes' => filesize($directory.'/recap.mp4'), 'segments' => count($lines)];
        }
        if ($audioOutput) {
            $file = Storage::disk('local')->path($audioOutput);
            $probe = $this->runtime->probe($file);
            if (! collect($probe['streams'] ?? [])->firstWhere('codec_type', 'audio') || (float) ($probe['format']['duration'] ?? 0) <= 0) {
                throw new MediaFailure('render_verification_failed');
            }
            $metadata = ['format' => $settings['output'], 'duration' => (float) $probe['format']['duration'], 'bytes' => filesize($file), 'segments' => count($lines), 'audioTrack' => $settings['audio_track']];
        }
        $metadata['styled'] = true;
        $stage('verify', true);

        return ['video' => $video, 'audio' => $audioOutput, 'subtitles' => $base.'recap.srt', 'metadata' => $metadata];
    }

    /**
     * Voices every included line exactly as dub() will (same calls, same cached files), without
     * cutting any scene. In the split queue layout this runs on an AI worker, so the CPU worker's
     * dub() finds every voice ready and only encodes.
     */
    public function prepareVoices(MediaRun $run, string $directory, callable $cancelled, callable $progress): void
    {
        $settings = MediaSettings::normalize($run->settings);
        $included = array_values(array_filter($run->lines ?? [], fn (array $line): bool => $line['included'] ?? true));
        if ($included === []) {
            return;
        }
        if ($settings['workflow'] !== 'movie') {
            $audioOnly = in_array($settings['output'], ['mp3', 'wav'], true);
            $source = $this->storage->materialize($run->project, $run->project->source_path);
            $videoEnd = $audioOnly ? null : $this->videoEnd($source, (float) $run->project->metadata['duration']);
            $sourceEnd = min((float) $run->project->metadata['duration'], $videoEnd ?? PHP_FLOAT_MAX);
            $allAudioMuted = collect($run->lines ?? [])->filter(fn (array $line): bool => $line['included'] ?? true)->every(fn (array $line): bool => $line['audio_muted'] ?? false);
            $this->dubbedTimeline($run, $included, $settings, $directory, $cancelled, $progress, $sourceEnd, $allAudioMuted);

            return;
        }
        $voices = app(MediaVoices::class);
        app(ParallelVoices::class)->prefetch($run->project, $this->voicedMovieLines($included, $settings), $settings, $directory, $run->id);
        foreach ($included as $lineIndex => $line) {
            if ($cancelled()) {
                throw new MediaFailure('cancelled');
            }
            if (! (MediaNarrationFit::enabled($settings) && ($line['audio_muted'] ?? false))) {
                $voices->prepareScene($voices->line($run->project, $line, $settings, $cancelled), $settings, $directory, $cancelled);
            }
            $progress((int) floor(($lineIndex + 1) / count($included) * 50));
        }
    }

    private function dub(MediaRun $run, string $source, string $directory, callable $cancelled, callable $progress, ?string $background, array $backgroundRanges, float $backgroundGain = 0.0): array
    {
        $settings = MediaSettings::normalize($run->settings);
        $pieces = [];
        $translated = [];
        $cursor = 0.0;
        $timeline = 0.0;
        $allAudioMuted = collect($run->lines ?? [])->filter(fn (array $line): bool => $line['included'] ?? true)->every(fn (array $line): bool => $line['audio_muted'] ?? false);
        $audioOnly = in_array($settings['output'], ['mp3', 'wav'], true);
        $included = array_values(array_filter($run->lines ?? [], fn (array $line): bool => $line['included'] ?? true));
        // Audio often runs a little past the last video frame (e.g. video 57.90 s, audio 57.98 s).
        // A piece that starts after the last frame has no picture to encode, so the tail stops at the
        // last frame and any scene starting after it shows a held last frame instead.
        $videoEnd = $audioOnly ? null : $this->videoEnd($source, (float) $run->project->metadata['duration']);
        $sourceEnd = min((float) $run->project->metadata['duration'], $videoEnd ?? PHP_FLOAT_MAX);
        if ($settings['workflow'] !== 'movie') {
            [$pieces, $translated, $cursor] = $this->dubbedTimeline($run, $included, $settings, $directory, $cancelled, $progress, $sourceEnd, $allAudioMuted);
        } else {
            app(ParallelVoices::class)->prefetch($run->project, $this->voicedMovieLines($included, $settings), $settings, $directory, $run->id);
        }
        foreach ($settings['workflow'] === 'movie' ? $included : [] as $lineIndex => $line) {
            if ($cancelled()) {
                throw new MediaFailure('cancelled');
            }
            if (MediaNarrationFit::enabled($settings) && ($line['audio_muted'] ?? false)) {
                $duration = self::sceneDuration($line, $settings, 0);
                $pieces[] = ['start' => $line['start'], 'length' => $line['end'] - $line['start'], 'duration' => $duration, 'voice' => null, 'muted' => true];
                $translated[] = [...$line, 'start' => $timeline, 'end' => $timeline + $duration];
                $timeline += $duration;
                $cursor = $line['end'];
                $progress((int) floor(($lineIndex + 1) / count($included) * 50));

                continue;
            }
            $prepared = app(MediaVoices::class)->line($run->project, $line, $settings, $cancelled);
            $prepared = app(MediaVoices::class)->prepareScene($prepared, $settings, $directory, $cancelled);
            $voice = $prepared['path'];
            $voiceLength = $prepared['duration'];
            $original = $line['end'] - $line['start'];
            $duration = self::sceneDuration($line, $settings, $voiceLength);
            $pieces[] = ['start' => $line['start'], 'length' => $original, 'duration' => $duration, 'voice' => $voice, 'voice_duration' => $prepared['raw_duration'], 'muted' => (bool) ($line['audio_muted'] ?? false)];
            $translated[] = [...$line, 'start' => $timeline, 'end' => $timeline + $duration];
            $timeline += $duration;
            $cursor = $line['end'];
            $progress((int) floor(($lineIndex + 1) / count($included) * 50));
        }
        $tail = $sourceEnd - $cursor;
        if ($settings['workflow'] !== 'movie' && $tail > 0.04) {
            $pieces[] = ['start' => $cursor, 'length' => $tail, 'duration' => $tail, 'voice' => null, 'muted' => $allAudioMuted];
        }
        $playlist = [];
        $encodes = [];
        $checkpoints = [];
        foreach ($pieces as $index => $piece) {
            $name = sprintf($audioOnly ? 'clip-%05d.wav' : 'clip-%05d.mp4', $index);
            $destination = $directory.'/'.$name;
            $signature = hash('sha256', json_encode([self::AUDIO_REVISION, $piece, $settings, $source, $background], JSON_THROW_ON_ERROR));
            $checkpoint = $destination.'.sha256';
            $playlist[] = "file '".$name."'";
            if (is_file($destination) && is_file($checkpoint) && hash_equals($signature, trim(file_get_contents($checkpoint)))) {
                continue;
            }
            $held = $videoEnd !== null && $piece['start'] > $videoEnd - 0.05;
            $videoStart = $held ? max(0.0, $videoEnd - 0.1) : $piece['start'];
            $args = ['-nostdin', '-v', 'error', '-y', '-ss', (string) $videoStart, '-t', (string) ($held ? 0.1 : $piece['length']), '-i', $source];
            if ($piece['voice']) {
                array_push($args, '-i', $piece['voice']);
            } else {
                array_push($args, '-f', 'lavfi', '-i', 'anullsrc=r=48000:cl=stereo');
            }
            if ($background) {
                array_push($args, '-ss', (string) MediaBackground::offset($backgroundRanges, (float) $piece['start']), '-t', (string) $piece['length'], '-i', $background);
            }
            $filter = ($audioOnly ? '' : ($held
                ? '[0:v]setpts=PTS-STARTPTS,fps=30,scale=trunc(iw/2)*2:trunc(ih/2)*2,setsar=1,tpad=stop_mode=clone:stop_duration='.($piece['duration'] + 0.1).'[v];'
                : '[0:v]setpts=(PTS-STARTPTS)*'.($piece['duration'] / $piece['length']).',fps=30,scale=trunc(iw/2)*2:trunc(ih/2)*2,setsar=1,tpad=stop_mode=clone:stop_duration=0.1[v];')).'[1:a]'.($piece['voice'] ? app(MediaVoices::class)->sceneFilter($piece['voice_duration'], $piece['voice_fit'] ?? $piece['duration'], $settings) : $this->tempo(1)).',volume='.($piece['voice'] && ! ($piece['muted'] ?? false) ? $settings['voice_volume'] : 0).',aresample=48000,aformat=channel_layouts=stereo,apad,atrim=duration='.$piece['duration'].'[a1]';
            if ($background) {
                $filter .= ';[2:a]'.$this->tempo($piece['length'] / $piece['duration']).',volume='.(($piece['muted'] ?? false) ? 0 : $backgroundGain).',aresample=48000,aformat=channel_layouts=stereo,apad[bg]';
                if (MediaSettings::fastBackground($settings) && $piece['voice']) {
                    // The original sound still holds the original voices: always ducked, and harder.
                    $filter .= ';[a1]asplit=2[voice][side];[bg][side]'.self::FAST_DUCK.'[ducked];[voice][ducked]amix=inputs=2:normalize=0,alimiter=limit=0.95:level=false[a]';
                } elseif ($settings['duck_background'] && $piece['voice']) {
                    $filter .= ';[a1]asplit=2[voice][side];[bg][side]sidechaincompress=threshold=0.03:ratio=4:attack=20:release=250[ducked];[voice][ducked]amix=inputs=2:normalize=0,alimiter=limit=0.95:level=false[a]';
                } else {
                    $filter .= ';[a1][bg]amix=inputs=2:normalize=0,alimiter=limit=0.95:level=false[a]';
                }
            } else {
                $filter .= ';[a1]anull[a]';
            }
            array_push($args, '-filter_complex', $filter);
            if (! $audioOnly) {
                array_push($args, '-map', '[v]', '-c:v', 'libx264', '-preset', 'fast', '-crf', '21', '-pix_fmt', 'yuv420p');
            }
            array_push($args, '-map', '[a]', '-t', (string) $piece['duration'], '-c:a', $audioOnly ? 'pcm_s16le' : 'aac', '-ar', '48000', '-threads', '2', $destination);
            $encodes[$index] = $args;
            $checkpoints[$index] = [$checkpoint, $signature];
        }
        // The pieces are independent: a few are encoded at once (each exactly as before), which
        // keeps both CPUs busy between the short encodes. The playlist keeps the original order.
        $done = count($pieces) - count($encodes);
        $progress(50 + (int) floor($done / max(1, count($pieces)) * 45));
        $this->runtime->executeAll('ffmpeg', $encodes, (int) config('media.clip_parallel', 2), timeout: 180, cancelled: $cancelled,
            finished: function (int $index) use ($checkpoints, &$done, $pieces, $progress): void {
                file_put_contents($checkpoints[$index][0], $checkpoints[$index][1], LOCK_EX);
                $done++;
                $progress(50 + (int) floor($done / count($pieces) * 45));
            });
        file_put_contents($directory.'/clips.txt', implode("\n", $playlist));
        $combined = $directory.($audioOnly ? '/dubbed.wav' : '/dubbed.mp4');
        $this->runtime->execute('ffmpeg', [
            '-nostdin', '-v', 'error', '-y', '-f', 'concat', '-safe', '1', '-i', 'clips.txt', '-c', 'copy', $combined,
        ], directory: $directory, timeout: 180, cancelled: $cancelled, progress: fn (int $percent) => $progress(95 + (int) floor($percent * 0.05)), duration: $timeline + max(0, $settings['workflow'] !== 'movie' ? $tail : 0));

        return [$combined, $translated];
    }

    /** The source's own sound as a WAV (fast keep-background), made once per run. */
    private function originalAudio(string $source, string $directory, callable $cancelled): string
    {
        $file = $directory.'/original-background.wav';
        if (is_file($file) && filesize($file) > 44) {
            return $file;
        }
        $this->runtime->execute('ffmpeg', ['-nostdin', '-v', 'error', '-y', '-i', $source, '-vn', '-map', '0:a:0', '-ac', '2', '-ar', '44100', '-c:a', 'pcm_s16le', '-f', 'wav', $file.'.partial'],
            timeout: 300, cancelled: $cancelled);
        rename($file.'.partial', $file);

        return $file;
    }

    /** Movie recap lines that get a voice (a muted scene keeps no narration when the narration is fitted). */
    private function voicedMovieLines(array $included, array $settings): array
    {
        return array_values(array_filter($included, fn (array $line): bool => ! (MediaNarrationFit::enabled($settings) && ($line['audio_muted'] ?? false))));
    }

    /** Time of the last video frame (falls back to the container duration when the stream has none). */
    private function videoEnd(string $source, float $fallback): float
    {
        try {
            $video = collect($this->runtime->probe($source)['streams'] ?? [])->firstWhere('codec_type', 'video');
            $end = (float) ($video['duration'] ?? 0);

            return $end > 0 ? $end : $fallback;
        } catch (MediaFailure) {
            return $fallback;
        }
    }

    /**
     * Existing Recap (dubbing): the original picture and timing never change and the narrator always
     * speaks at the natural ZATLAN pace. Voices are placed by DubTimeline (using the quiet time around
     * each speech); a line that still would not fit is rewritten shorter once and voiced again, and
     * only a small remainder is sped up.
     *
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: float}
     */
    private function dubbedTimeline(MediaRun $run, array $included, array $settings, string $directory, callable $cancelled, callable $progress, float $sourceEnd, bool $allAudioMuted): array
    {
        $voices = app(MediaVoices::class);
        $language = $settings['narration_lang'] ?? 'my';
        $prepare = function (array $line) use ($voices, $run, $settings, $directory, $cancelled): array {
            if ($cancelled()) {
                throw new MediaFailure('cancelled');
            }

            return $voices->prepareScene($voices->line($run->project, $line, $settings, $cancelled), $settings, $directory, $cancelled);
        };
        app(ParallelVoices::class)->prefetch($run->project, $included, $settings, $directory, $run->id);
        $prepared = [];
        foreach ($included as $i => $line) {
            $prepared[$i] = $prepare($line);
            $progress((int) floor(($i + 1) / max(1, count($included)) * 40));
        }
        $items = fn (): array => array_map(fn (array $line, int $i): array => ['start' => (float) $line['start'], 'end' => (float) $line['end'], 'voice' => (float) $prepared[$i]['duration']], $included, array_keys($included));
        $plan = DubTimeline::plan($items(), $sourceEnd);
        $rewritten = 0;
        $quickened = 0;
        $sameSubtitles = in_array($settings['subtitle_lang'] ?? 'same', ['same', $language], true);
        foreach ($plan as $i => $slot) {
            if ($slot['rate'] <= DubTimeline::MAX_RATE || ($included[$i]['audio_muted'] ?? false) || trim((string) ($included[$i]['text'] ?? '')) === '') {
                continue;
            }
            $room = (float) $slot['room'];
            // Too long for the time the original allows: say it more concisely (up to two rewrites,
            // the second a little shorter) instead of speeding the voice up, which changes its colour.
            foreach ([0.95, 0.88] as $share) {
                if ($prepared[$i]['duration'] <= $room * DubTimeline::MAX_RATE) {
                    break;
                }
                $text = (string) $included[$i]['text'];
                $seconds = max(0.5, $room * $share);
                $units = max(1, SpokenText::syllables(SpokenText::prepare($text, $language)));
                // This narrator's own pace on this line decides how many syllables fit.
                $syllables = max(2, (int) floor(min($seconds * MediaVoices::pace(), $units * $seconds / max(0.1, (float) $prepared[$i]['duration']))));
                try {
                    $shorter = Cache::remember('dub-fit:'.hash('sha256', json_encode([$text, $syllables, $language, 'v2'], JSON_UNESCAPED_UNICODE)), now()->addDays(30),
                        fn (): string => app(GeminiClient::class)->fitLine($text, $syllables, $seconds, $language));
                } catch (MediaFailure $failure) {
                    if ($failure->reason === 'cancelled') {
                        throw $failure;
                    }
                    break;
                }
                if (SpokenText::syllables($shorter) >= SpokenText::syllables($text) && mb_strlen($shorter) >= mb_strlen($text)) {
                    break;
                }
                $included[$i] = [...$included[$i], 'text' => $shorter, ...($sameSubtitles ? ['subtitle_text' => $shorter] : [])];
                $prepared[$i] = $prepare($included[$i]);
                $rewritten++;
            }
            // Still a little long: ask the narrator for a real faster take (same voice), not the computer.
            if ($prepared[$i]['duration'] > $room * DubTimeline::MAX_RATE && VoiceDirection::engine($settings) === VoiceDirection::ENGINE) {
                $faster = $prepare([...$included[$i], 'voice_pace_hint' => min(1.35, (float) $prepared[$i]['duration'] / $room * 1.02)]);
                if ($faster['duration'] < $prepared[$i]['duration']) {
                    $prepared[$i] = $faster;
                    $quickened++;
                }
            }
        }
        $progress(48);
        $plan = DubTimeline::plan($items(), $sourceEnd);
        $rates = array_column($plan, 'rate');
        Log::info('Dub timeline', ['run' => $run->id, 'lines' => count($plan), 'rewritten' => $rewritten, 'faster_takes' => $quickened,
            'sped_up' => count(array_filter($rates, fn (float $rate): bool => $rate > 1.0)), 'max_rate' => $rates === [] ? 1.0 : max($rates)]);
        $pieces = [];
        $translated = [];
        $cursor = 0.0;
        foreach ($plan as $i => $slot) {
            if ($slot['begin'] - $cursor > 0.04) {
                $pieces[] = ['start' => $cursor, 'length' => $slot['begin'] - $cursor, 'duration' => $slot['begin'] - $cursor, 'voice' => null, 'muted' => $allAudioMuted];
            }
            $line = $included[$i];
            $pieces[] = ['start' => $slot['begin'], 'length' => $slot['length'], 'duration' => $slot['length'], 'voice' => $prepared[$i]['path'],
                'voice_duration' => $prepared[$i]['raw_duration'], 'voice_fit' => max(0.05, $slot['speak']), 'muted' => (bool) ($line['audio_muted'] ?? false)];
            // Captions stay up while the voice speaks (at least as long as the original speech).
            $shown = max($slot['speak'], min($slot['length'], (float) $line['end'] - $slot['begin']));
            $translated[] = [...$line, 'start' => $slot['begin'], 'end' => $slot['begin'] + $shown];
            $cursor = $slot['begin'] + $slot['length'];
        }
        $progress(50);

        return [$pieces, $translated, $cursor];
    }

    public static function sceneDuration(array $line, array $settings, float $voiceDuration): float
    {
        $sourceDuration = $line['end'] - $line['start'];

        if (MediaNarrationFit::enabled($settings)) {
            return (float) ($line['planned_duration'] ?? $sourceDuration);
        }

        if ($settings['workflow'] !== 'movie') {
            return max($voiceDuration, $sourceDuration);
        }
        // A planned length longer than the voice shortens toward the voice (the clip plays a little
        // faster, up to max_video_speed) so the voice is never drawn out to fill the plan.
        $planned = (float) ($line['planned_duration'] ?? $sourceDuration);
        if ($voiceDuration > 0 && ! ($line['audio_muted'] ?? false)) {
            $planned = min($planned, $voiceDuration / MediaVoices::MIN_FILL);
        }

        return max($voiceDuration, $sourceDuration / $settings['max_video_speed'], $planned);
    }

    private function tempo(float $rate): string
    {
        $parts = [];
        while ($rate < 0.5) {
            $parts[] = 'atempo=0.5';
            $rate /= 0.5;
        }
        while ($rate > 2) {
            $parts[] = 'atempo=2';
            $rate /= 2;
        }
        $parts[] = 'atempo='.$rate;

        return implode(',', $parts);
    }

    /** @return list<string> */
    private function sourceAudioFilters(array $lines): array
    {
        if ($lines !== [] && collect($lines)->every(fn (array $line): bool => $line['audio_muted'] ?? false)) {
            return ['-af', 'volume=0'];
        }
        $filters = [];
        foreach ($lines as $line) {
            if ($line['audio_muted'] ?? false) {
                $start = number_format((float) $line['start'], 6, '.', '');
                $end = number_format((float) $line['end'], 6, '.', '');
                $filters[] = "volume=0:enable='gte(t,{$start})*lt(t,{$end})'";
            }
        }

        return $filters === [] ? [] : ['-af', implode(',', $filters)];
    }

    private function writeSubtitles(array $lines, array $settings, string $directory, int $width, int $height): void
    {
        [$width, $height] = $this->dimensions($settings, ['width' => $width, 'height' => $height]);
        $color = ltrim($settings['subtitle_color'], '#');
        $assColor = '&H00'.substr($color, 4, 2).substr($color, 2, 2).substr($color, 0, 2);
        $fontSize = $settings['subtitle_size'] > 0 ? $settings['subtitle_size'] : max(18, (int) round($height * 0.038));
        $fontName = $settings['subtitle_font'];
        $bold = $settings['subtitle_bold'] ? -1 : 0;
        $outline = $settings['subtitle_outline'];
        $shadow = $settings['subtitle_shadow'];
        $alignment = match ($settings['subtitle_position']) {
            'top' => 8, 'middle' => 5, default => 2
        };
        $box = $settings['subtitle_background'] ? 3 : 1;
        $opacity = sprintf('%02X', (int) round((1 - $settings['subtitle_opacity']) * 255));
        $margin = max(15, (int) round($height * $settings['subtitle_lift']));
        $ass = "[Script Info]\nScriptType: v4.00+\nPlayResX: {$width}\nPlayResY: {$height}\nWrapStyle: 0\n\n[V4+ Styles]\nFormat: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\nStyle: Default,{$fontName},{$fontSize},{$assColor},&H000000FF,&H00101010,&H{$opacity}000000,{$bold},0,0,0,100,100,0,0,{$box},{$outline},{$shadow},{$alignment},25,25,{$margin},1\n\n[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n";
        $srt = [];
        $captions = [];
        foreach ($lines as $line) {
            if ($line['subtitle_hidden'] ?? false) {
                continue;
            }
            $text = trim((string) ($line['subtitle_text'] ?? $line['text']));
            $parts = [];
            while (mb_strlen($text) > 100) {
                $parts[] = mb_substr($text, 0, 100);
                $text = mb_substr($text, 100);
            }
            if ($text !== '') {
                $parts[] = $text;
            }
            $size = max(1, array_sum(array_map('mb_strlen', $parts)));
            $cursor = (float) $line['start'];
            foreach ($parts as $part) {
                $end = $cursor + ($line['end'] - $line['start']) * mb_strlen($part) / $size;
                $captions[] = [...$line, 'start' => $cursor, 'end' => $end, 'subtitle_text' => $part];
                $cursor = $end;
            }
        }
        foreach ($captions as $index => $line) {
            $text = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', ($line['subtitle_text'] ?? $line['text'])));
            $srtText = str_replace(['-->', '<', '>'], ['→', '‹', '›'], $text);
            $srt[] = ($index + 1)."\n".$this->timestamp($line['start']).' --> '.$this->timestamp($line['end'])."\n".$srtText."\n";
            $assText = str_replace(['\\', '{', '}'], ['＼', '｛', '｝'], $text);
            $ass .= 'Dialogue: 0,'.$this->timestamp($line['start'], true).','.$this->timestamp($line['end'], true).',Default,,0,0,0,,'.$assText."\n";
        }
        file_put_contents($directory.'/recap.srt', implode("\n", $srt));
        file_put_contents($directory.'/recap.ass', $ass);
        if ($settings['output'] !== 'burn' || ! $settings['burn_subtitles']) {
            return;
        }
        if (! is_dir($directory.'/fonts')) {
            mkdir($directory.'/fonts', 0755, true);
        }
        $font = config('media.font_directory').'/Padauk-Regular.ttf';
        if ($settings['subtitle_font'] !== 'Padauk') {
            $font = PHP_OS_FAMILY === 'Windows' ? 'C:/Windows/Fonts/'.($settings['subtitle_font'] === 'Arial' ? 'arial.ttf' : 'tahoma.ttf') : config('media.font_directory').'/'.$settings['subtitle_font'].'.ttf';
        }
        if (! is_file($font)) {
            throw new MediaFailure('subtitle_font_missing');
        }
        copy($font, $directory.'/fonts/'.basename($font));
    }

    private function timestamp(float $seconds, bool $ass = false): string
    {
        $ticks = (int) round($seconds * ($ass ? 100 : 1000));
        $unit = $ass ? 100 : 1000;
        $whole = intdiv($ticks, $unit);
        $fraction = $ticks % $unit;

        return sprintf($ass ? '%d:%02d:%02d.%02d' : '%02d:%02d:%02d,%03d', intdiv($whole, 3600), intdiv($whole, 60) % 60, $whole % 60, $fraction);
    }

    private function dimensions(array $settings, array $metadata): array
    {
        $w = max(2, (int) floor($metadata['width'] / 2) * 2);
        $h = max(2, (int) floor($metadata['height'] / 2) * 2);
        $ceiling = match ($settings['quality'] ?? 'source') {
            '720p' => 720, '1080p' => 1080, default => min($w, $h)
        };
        $factor = min(1, $ceiling / min($w, $h));
        $w = max(2, (int) floor($w * $factor / 2) * 2);
        $h = max(2, (int) floor($h * $factor / 2) * 2);
        if ($settings['aspect'] === 'original') {
            return [$w, $h];
        }
        $short = min(1080, $w, $h);

        return match ($settings['aspect']) {
            '9:16' => [$short, (int) round($short * 16 / 9 / 2) * 2],
            '16:9' => [(int) round($short * 16 / 9 / 2) * 2, $short],
            default => [$short, $short],
        };
    }

    private function blurFilter(int $radius): string
    {
        return "boxblur=luma_radius='min({$radius},max(0,floor(min(w,h)/2)-1))':luma_power=2:chroma_radius='min({$radius},max(0,floor(min(cw,ch)/2)-1))':chroma_power=2";
    }

    /**
     * Whether this export carries the ZATLAN watermark: decided by the plan the run was
     * reserved under (its usage snapshot), so a later plan change cannot alter a running export.
     */
    public static function watermarked(MediaRun $run): bool
    {
        return (bool) (self::reservedDefinition($run)['watermark'] ?? false);
    }

    /** Highest export resolution (short side, 720 or 1080) allowed by the plan the run was reserved under; null = no cap. */
    public static function resolutionCap(MediaRun $run): ?int
    {
        $cap = (int) (self::reservedDefinition($run)['max_resolution'] ?? 0);

        return in_array($cap, [720, 1080], true) ? $cap : null;
    }

    /** Lowers the chosen output quality to the plan cap; a lower choice than the cap is kept. */
    public static function capResolution(array $settings, ?int $cap, array $metadata): array
    {
        if ($cap === null) {
            return $settings;
        }
        $chosen = match ($settings['quality'] ?? 'source') {
            '720p' => 720, '1080p' => 1080, default => min((int) ($metadata['width'] ?? 0), (int) ($metadata['height'] ?? 0)) ?: PHP_INT_MAX,
        };
        if ($chosen > $cap) {
            $settings['quality'] = $cap === 720 ? '720p' : '1080p';
        }

        return $settings;
    }

    /** Whether the plan the run was reserved under includes a package feature (always in local Studio testing). */
    public static function planAllows(MediaRun $run, string $feature): bool
    {
        if (StudioTesting::for($run->project?->user)) {
            return true;
        }

        $definition = self::reservedDefinition($run);
        if ($definition === [] && ! UsageRecord::where('media_run_id', $run->id)->exists()) {
            // Render Preview has no reservation: it follows the customer's current plan, like the export will.
            $definition = CustomerPackageAssignment::current()->where('user_id', $run->project?->user_id)->first()?->effectiveSnapshot()['definition'] ?? [];
        }

        return (bool) (PackageCatalog::features($definition)[$feature] ?? false);
    }

    private static function reservedDefinition(MediaRun $run): array
    {
        $snapshot = UsageRecord::where('media_run_id', $run->id)->value('package_snapshot');
        $snapshot = is_string($snapshot) ? json_decode($snapshot, true) : $snapshot;

        return is_array($snapshot['definition'] ?? null) ? $snapshot['definition'] : [];
    }

    /** Space the Brand Kit mark keeps free: burned-in subtitles at the top or bottom, and the ZATLAN watermark corner. */
    private function brandLayout(array $settings, int $h, bool $watermark): array
    {
        $reserve = 0;
        if ($settings['burn_subtitles'] && $settings['output'] === 'burn') {
            $font = $settings['subtitle_size'] > 0 ? $settings['subtitle_size'] : max(18, (int) round($h * 0.038));
            $reserve = max(15, (int) round($h * $settings['subtitle_lift'])) + (int) round($font * 2.4);
        }

        return ['top' => $settings['subtitle_position'] === 'top' ? $reserve : 0, 'bottom' => $settings['subtitle_position'] === 'bottom' ? $reserve : 0, 'avoid' => $watermark ? 'tr' : null];
    }

    private function filters(array $settings, array $metadata, bool $watermark = false, string $output = '[v]', ?string $backdrop = null): string
    {
        [$w, $h] = $this->dimensions($settings, $metadata);
        $filter = '';
        if ($settings['aspect'] !== 'original' && in_array($settings['fill'], ['auto', 'blur'], true)) {
            $filter = '[0:v]split=2[bg][fg];[bg]scale='.$w.':'.$h.':force_original_aspect_ratio=increase,crop='.$w.':'.$h.','.$this->blurFilter(20).'[back];[fg]scale='.$w.':'.$h.':force_original_aspect_ratio=decrease[front];[back][front]overlay=(W-w)/2:(H-h)/2,setsar=1[base]';
        } elseif ($settings['aspect'] !== 'original' && $settings['fill'] === 'crop') {
            $filter = '[0:v]scale='.$w.':'.$h.':force_original_aspect_ratio=increase,crop='.$w.':'.$h.',setsar=1[base]';
        } else {
            $filter = '[0:v]scale='.$w.':'.$h.':force_original_aspect_ratio=decrease,pad='.$w.':'.$h.':(ow-iw)/2:(oh-ih)/2:color=black,setsar=1[base]';
        }
        if ($settings['cover_mode'] === 'manual') {
            $top = min($h - 2, (int) floor($settings['cover_top'] * $h / 2) * 2);
            $height = min($h - $top, max(2, (int) floor($settings['cover_height'] * $h / 2) * 2));
            if ($settings['cover_style'] === 'dark_box') {
                $filter .= ';[base]drawbox=x=0:y='.$top.':w=iw:h='.$height.':color=black@0.9:t=fill[covered]';
            } else {
                $filter .= ';[base]split=2[main][band];[band]crop=iw:'.$height.':0:'.$top.','.$this->blurFilter(8).'[blur];[main][blur]overlay=0:'.$top.'[covered]';
            }
        } else {
            $filter .= ';[base]null[covered]';
        }

        $final = $watermark ? '[marked]' : $output;
        if ($backdrop !== null) {
            $filter .= ';[covered]split=2[coveredpicture]'.$backdrop;
        }
        $covered = $backdrop !== null ? '[coveredpicture]' : '[covered]';
        $filter .= $settings['burn_subtitles'] ? ';'.$covered.'ass=recap.ass:fontsdir=fonts'.$final : ';'.$covered.'null'.$final;
        if ($watermark) {
            // Logo in the top-right corner (subtitles sit at the bottom), ~18% of the shorter side, 60% opacity.
            $width = max(64, (int) (round(min($w, $h) * 0.18 / 2) * 2));
            $margin = max(12, (int) round(min($w, $h) * 0.03));
            $filter .= ';[1:v]scale='.$width.':-2,format=rgba,colorchannelmixer=aa=0.6[logo];[marked][logo]overlay=W-w-'.$margin.':'.$margin.':format=auto'.$output;
        }

        return $filter;
    }
}
