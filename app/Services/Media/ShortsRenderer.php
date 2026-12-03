<?php

namespace App\Services\Media;

use App\Exceptions\MediaFailure;
use App\Models\MediaRun;
use App\Services\Brand\BrandComposer;
use App\Services\Brand\BrandPlan;
use App\Support\MediaSettings;

/**
 * Renders every included Shorts clip as its own vertical MP4 (1080×1920, or 720×1280 when the
 * plan caps resolution) with the original audio, the chosen framing, the animated captions
 * and the plan watermark, plus a poster frame for each clip.
 */
class ShortsRenderer
{
    public function __construct(private MediaRuntime $runtime, private MediaStorage $storage, private ShortsCaptions $captions) {}

    /** @return list<array{index: int, title: string, start: float, end: float, duration: float, path: string, poster: string, bytes: int, width: int, height: int}> */
    public function render(MediaRun $run, string $directory, callable $stage, callable $cancelled): array
    {
        $project = $run->project;
        $settings = MediaSettings::normalize($run->settings);
        $clips = array_values(array_filter($run->lines ?? [], fn (array $clip): bool => $clip['included'] ?? true));
        if ($clips === []) {
            throw new MediaFailure('invalid_script');
        }
        [$width, $height] = MediaRenderer::resolutionCap($run) === 720 ? [720, 1280] : [1080, 1920];
        $source = $this->storage->materialize($project, $project->source_path);
        $this->fonts($directory);
        $watermark = MediaRenderer::watermarked($run);
        $base = 'media/'.$project->id.'/runs/'.$run->id.'/';
        $total = array_sum(array_map(fn ($clip) => $clip['end'] - $clip['start'], $clips));
        $done = 0.0;
        $results = [];
        $stage('render');
        foreach ($clips as $number => $clip) {
            $length = round((float) $clip['end'] - (float) $clip['start'], 3);
            $name = 'short-'.($number + 1);
            file_put_contents($directory.'/'.$name.'.ass', $this->captions->script($clip, $settings, $width, $height));
            $args = ['-nostdin', '-v', 'error', '-y', '-ss', (string) $clip['start'], '-t', (string) $length, '-i', $source];
            if ($watermark) {
                array_push($args, '-i', resource_path('brand/zatlan-logo.png'));
            }
            // Brand mark keeps clear of the platform buttons and caption area at the top and bottom.
            $brand = app(BrandComposer::class)->plan($run, $settings, $directory, $width, $height, $length, ['top' => (int) round($height * 0.06), 'bottom' => (int) round($height * 0.1), 'avoid' => $watermark ? 'br' : null]);
            array_push($args, ...$brand->inputs($watermark ? 2 : 1));
            array_push($args, '-filter_complex', $this->graph($settings['shorts_framing'], (float) ($clip['focus_x'] ?? 0.5), $width, $height, $length, $name.'.ass', $watermark,
                (bool) $settings['shorts_cover'], $brand),
                '-map', '[v]', '-map', '[a]', '-c:v', 'libx264', '-preset', 'fast', '-crf', '20', '-pix_fmt', 'yuv420p', '-r', '30',
                '-c:a', 'aac', '-b:a', '192k', '-ar', '48000', '-movflags', '+faststart', '-map_metadata', '-1', '-threads', '2', $directory.'/'.$name.'.mp4');
            $offset = $done;
            $this->runtime->execute('ffmpeg', $args, directory: $directory, timeout: 900, cancelled: $cancelled,
                progress: fn (int $percent) => $stage('render', false, (int) floor(($offset + $length * $percent / 100) / max(1, $total) * 100)), duration: $length + $brand->extraSeconds());
            $this->runtime->execute('ffmpeg', ['-nostdin', '-v', 'error', '-y', '-ss', (string) round(min($length * 0.3, 3), 2), '-i', $directory.'/'.$name.'.mp4', '-frames:v', '1', '-q:v', '3', $directory.'/'.$name.'.jpg'], directory: $directory, timeout: 60, cancelled: $cancelled);
            $done += $length;
            $results[] = ['index' => (int) ($clip['index'] ?? $number), 'title' => (string) ($clip['title'] ?? ''), 'start' => (float) $clip['start'], 'end' => (float) $clip['end'],
                'path' => $base.$name.'.mp4', 'poster' => $base.$name.'.jpg', 'file' => $directory.'/'.$name.'.mp4'];
        }
        $stage('render', true);
        $stage('verify');
        foreach ($results as &$result) {
            $probe = $this->runtime->probe($result['file']);
            $video = collect($probe['streams'] ?? [])->firstWhere('codec_type', 'video');
            $duration = (float) ($probe['format']['duration'] ?? 0);
            if (! $video || ! collect($probe['streams'] ?? [])->firstWhere('codec_type', 'audio') || $duration <= 0.5 || ! is_file(str_replace('.mp4', '.jpg', $result['file']))) {
                throw new MediaFailure('render_verification_failed');
            }
            $result = [...$result, 'duration' => round($duration, 2), 'bytes' => filesize($result['file']), 'width' => (int) $video['width'], 'height' => (int) $video['height']];
            unset($result['file']);
        }
        unset($result);
        $stage('verify', true);

        return $results;
    }

    /** Framing → vertical canvas, captions burned in, short fades, optional watermark. */
    /** Share of the source height kept when original subtitles are hidden: the strip below it is cut off. */
    public const SUBTITLE_FREE_SHARE = 0.76;

    public function graph(string $framing, float $focus, int $width, int $height, float $length, string $ass, bool $watermark, bool $hideSubtitles = false, ?BrandPlan $brand = null): string
    {
        $focus = max(0, min(1, $focus));
        // Hiding the source's own burned-in subtitles cuts off the bottom strip before framing,
        // so they never appear (no blur band).
        $prefix = '';
        $input = '[0:v]';
        if ($hideSubtitles) {
            $prefix = '[0:v]crop=iw:trunc(ih*'.self::SUBTITLE_FREE_SHARE.'/2)*2:0:0[clean];';
            $input = '[clean]';
        }
        $video = $framing === 'blur'
            ? $input.'split=2[bg][fg];[bg]scale='.$width.':'.$height.':force_original_aspect_ratio=increase,crop='.$width.':'.$height.",boxblur=luma_radius='min(24,max(0,floor(min(w,h)/2)-1))':luma_power=2,eq=brightness=-0.08[back];"
                .'[fg]scale='.$width.':'.$height.':force_original_aspect_ratio=decrease[front];[back][front]overlay=(W-w)/2:(H-h)/2'
            : $input.'scale='.$width.':'.$height.':force_original_aspect_ratio=increase,crop='.$width.':'.$height.':(iw-'.$width.')*'.($framing === 'smart' ? round($focus, 3) : 0.5).':(ih-'.$height.')/2';
        $fadeOut = max(0, round($length - 0.25, 2));
        $brand ??= BrandPlan::none();
        // With an end card the clip runs straight into it (no fade to black); the card's background
        // is the clip's picture before the captions.
        $card = $brand->hasOutro();
        $graph = $prefix.$video.',setsar=1,fps=30'.($card ? ',split=2[shortpicture][cardbackdrop];[shortpicture]' : ',').'ass='.$ass.':fontsdir=fonts,fade=t=in:st=0:d=0.2'
            .($card ? '' : ',fade=t=out:st='.$fadeOut.':d=0.25').($watermark ? '[marked]' : '[pictured]');
        if ($watermark) {
            $logo = (int) round($width * 0.2);
            $graph .= ';[1:v]scale='.$logo.':-2,format=rgba,colorchannelmixer=aa=0.6[logo];[marked][logo]overlay=W-w-'.(int) round($width * 0.04).':H-h-'.(int) round($height * 0.07).':format=auto[pictured]';
        }

        return $graph.';[0:a]aresample=48000,afade=t=in:st=0:d=0.15,afade=t=out:st='.$fadeOut.':d=0.25[sound];'.$brand->finish('[pictured]', '[sound]', $length, $card ? '[cardbackdrop]' : null);
    }

    /** Display fonts for every caption style, plus Padauk for Burmese. */
    private function fonts(string $directory): void
    {
        if (! is_dir($directory.'/fonts')) {
            mkdir($directory.'/fonts', 0755, true);
        }
        foreach ([...glob(resource_path('fonts/shorts/*.ttf')) ?: [], config('media.font_directory').'/Padauk-Regular.ttf'] as $font) {
            if (is_file($font) && ! is_file($directory.'/fonts/'.basename($font))) {
                copy($font, $directory.'/fonts/'.basename($font));
            }
        }
    }
}
