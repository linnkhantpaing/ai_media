<?php

namespace App\Services\Brand;

/**
 * What a single MP4 export adds on top of the picture: the customer's mark (logo or channel
 * name; in a corner, big and faint in the center, or hopping between corners), an outro card,
 * and background music that ducks under speech. Builds the ffmpeg inputs and filter graph pieces;
 * an empty plan passes the picture and sound through unchanged.
 */
final class BrandPlan
{
    /** Seconds the moving mark stays in each corner before hopping to the next. */
    public const HOP_SECONDS = 9;

    /** Moving mark path: diagonal hops, so one crop can never remove it. */
    private const HOPS = ['tr', 'bl', 'tl', 'br'];

    private ?int $logoInput = null;

    private ?int $musicInput = null;

    private ?int $imageInput = null;

    /**
     * @param  array{w: int, h: int, margin: int, top: int, bottom: int}  $frame
     */
    public function __construct(
        public readonly string $mark = 'off',
        public readonly string $corner = 'tr',
        public readonly string $size = 'm',
        public readonly float $opacity = 0.8,
        public readonly ?string $logo = null,
        public readonly ?array $logoSize = null,
        public readonly ?string $text = null,
        public readonly bool $outro = false,
        public readonly array $outroDesign = [],
        public readonly string $locale = 'en',
        public readonly array $labels = [],
        public readonly ?string $font = null,
        public readonly ?string $outroImage = null,
        public readonly ?string $music = null,
        public readonly float $musicVolume = 0.3,
        public readonly bool $duck = true,
        public readonly array $frame = ['w' => 1920, 'h' => 1080, 'margin' => 38, 'top' => 0, 'bottom' => 0],
    ) {}

    public static function none(): self
    {
        return new self;
    }

    public function hasMark(): bool
    {
        return $this->mark !== 'off' && ($this->logo !== null || ($this->text ?? '') !== '');
    }

    /** The mark is drawn with libass (channel name) rather than an image overlay. */
    public function textMark(): bool
    {
        return $this->hasMark() && $this->logo === null;
    }

    public function hasOutro(): bool
    {
        return $this->outro && ($this->logo !== null || ($this->text ?? '') !== '');
    }

    public function hasMusic(): bool
    {
        return $this->music !== null && $this->musicVolume > 0;
    }

    /** Sound has to go through the filter graph (outro silence or music mix). */
    public function shapesAudio(): bool
    {
        return $this->hasOutro() || $this->hasMusic();
    }

    public function extraSeconds(): float
    {
        return $this->hasOutro() ? $this->card()->seconds() : 0.0;
    }

    public function empty(): bool
    {
        return ! $this->hasMark() && ! $this->hasOutro() && ! $this->hasMusic();
    }

    /** Extra ffmpeg inputs; $next is the index the first one gets. */
    public function inputs(int $next): array
    {
        $args = [];
        if ($this->logo !== null && ($this->hasMark() || $this->hasOutro())) {
            $this->logoInput = $next++;
            array_push($args, '-i', $this->logo);
        }
        if ($this->hasMusic()) {
            $this->musicInput = $next++;
            array_push($args, '-stream_loop', '-1', '-i', $this->music);
        }
        if ($this->hasOutro() && $this->outroImage !== null && str_starts_with($this->card()->background(), 'image:')) {
            $this->imageInput = $next++;
            array_push($args, '-i', $this->outroImage);
        }

        return $args;
    }

    /**
     * Graph that takes the finished picture ($video) and sound ($audio) of the main part and
     * produces [v] and [a]. $duration is the main part's length in seconds. $backdrop (optional)
     * is the same picture without burned-in subtitles, used under the end card.
     */
    public function finish(string $video, string $audio, float $duration, ?string $backdrop = null): string
    {
        ['w' => $w, 'h' => $h] = $this->frame;
        $parts = [];
        $logoForMark = null;
        $logoForOutro = null;
        if ($this->logoInput !== null) {
            $useMark = $this->hasMark();
            $useOutro = $this->hasOutro();
            if ($useMark && $useOutro) {
                $parts[] = '['.$this->logoInput.':v]format=rgba,split=2[brandlogo1][brandlogo2]';
                [$logoForMark, $logoForOutro] = ['[brandlogo1]', '[brandlogo2]'];
            } elseif ($useMark) {
                $logoForMark = '['.$this->logoInput.':v]';
            } elseif ($useOutro) {
                $logoForOutro = '['.$this->logoInput.':v]';
            }
        }

        // $backdrop is the picture before subtitles and captions; without it, the picture before the mark.
        $clean = $backdrop;
        if ($this->hasOutro() && $clean === null) {
            $parts[] = $video.'split=2[brandpicture][brandclean]';
            $video = '[brandpicture]';
            $clean = '[brandclean]';
        }
        $marked = $video;
        if ($this->hasMark()) {
            $marked = '[brandmarked]';
            array_push($parts, ...$this->markParts($video, $logoForMark, $marked));
        }

        $finalVideo = $marked;
        $finalAudio = $audio;
        $total = $duration;
        if ($this->hasOutro()) {
            $d = $this->card()->seconds();
            $main = round($duration, 3);
            // The video plays to its last frame, then the card starts at once over that frame
            // (taken before the mark, so no logo is left over between the video and the card).
            $parts[] = $marked.'tpad=stop_mode=clone:stop_duration=1,trim=end='.$main.',setpts=PTS-STARTPTS,format=yuv420p,setsar=1[brandmain]';
            $parts[] = $clean.'tpad=stop_mode=clone:stop_duration='.($d + 1).',trim=start='.$main.':duration='.$d.',setpts=PTS-STARTPTS[brandtailraw]';
            array_push($parts, ...$this->outroParts('[brandtailraw]', $logoForOutro));
            $parts[] = $audio.'aresample=48000,aformat=sample_fmts=fltp:sample_rates=48000:channel_layouts=stereo,atrim=end='.$main.',apad=whole_dur='.$main.'[brandmainaudio]';
            $parts[] = '[brandmain][brandmainaudio][brandoutro][brandsilence]concat=n=2:v=1:a=1[brandjoined][brandjoinedaudio]';
            $finalVideo = '[brandjoined]';
            $finalAudio = '[brandjoinedaudio]';
            $total += $d;
        }

        if ($this->hasMusic()) {
            $total = round($total, 3);
            $fade = max(0, round($total - 2.5, 3));
            $parts[] = '['.$this->musicInput.':a]aresample=48000,aformat=sample_fmts=fltp:sample_rates=48000:channel_layouts=stereo,volume='.round($this->musicVolume, 3)
                .',atrim=duration='.$total.',afade=t=in:st=0:d=1.5,afade=t=out:st='.$fade.':d=2.5[brandmusic]';
            $parts[] = $finalAudio.'aresample=48000,aformat=sample_fmts=fltp:sample_rates=48000:channel_layouts=stereo[brandvoice]';
            if ($this->duck) {
                // Music dips while anyone speaks (narration or original dialogue) and comes back between phrases.
                $parts[] = '[brandvoice]asplit=2[brandvoicemix][brandvoicekey]';
                $parts[] = '[brandmusic][brandvoicekey]sidechaincompress=threshold=0.015:ratio=10:attack=15:release=400[brandducked]';
                $parts[] = '[brandvoicemix][brandducked]amix=inputs=2:normalize=0:duration=first,alimiter=limit=0.95:level=false[a]';
            } else {
                $parts[] = '[brandvoice][brandmusic]amix=inputs=2:normalize=0:duration=first,alimiter=limit=0.95:level=false[a]';
            }
        } else {
            $parts[] = $finalAudio.'anull[a]';
        }
        $parts[] = $finalVideo.'null[v]';

        return implode(';', $parts);
    }

    /**
     * The end card on its own (preview): $backdrop is a still frame input label used as the held
     * last frame. Produces [v] and [a].
     */
    public function cardOnly(string $backdrop): string
    {
        ['w' => $w, 'h' => $h] = $this->frame;
        $d = $this->card()->seconds();
        $parts = [$backdrop.'loop=loop=-1:size=1:start=0,setpts=N/30/TB,trim=duration='.$d.',scale='.$w.':'.$h.':force_original_aspect_ratio=increase,crop='.$w.':'.$h.',setsar=1[brandtailraw]'];
        array_push($parts, ...$this->outroParts('[brandtailraw]', $this->logoInput !== null ? '['.$this->logoInput.':v]' : null));
        $parts[] = '[brandoutro]null[v]';
        $parts[] = '[brandsilence]anull[a]';

        return implode(';', $parts);
    }

    /**
     * Graph parts drawing the end card over $tail (the held last frame, $d seconds from 0),
     * ending in [brandoutro] (picture) and [brandsilence] (its sound).
     *
     * @return list<string>
     */
    private function outroParts(string $tail, ?string $logo): array
    {
        ['w' => $w, 'h' => $h] = $this->frame;
        $card = $this->card();
        $d = $card->seconds();
        $parts = [];
        $background = $card->background();
        $ease = ',format=rgba,fade=t=in:st=0:d=0.3:alpha=1';
        if (str_starts_with($background, 'gradient:')) {
            [$from, $to] = OutroTemplates::GRADIENTS[substr($background, 9)];
            $parts[] = 'gradients=s='.$w.'x'.$h.':r=30:d='.$d.':c0=0x'.ltrim($from, '#').':c1=0x'.ltrim($to, '#').':x0=0:y0=0:x1='.$w.':y1='.$h.':speed=0.004,setsar=1'.$ease.'[brandgradient]';
            $parts[] = $tail.'[brandgradient]overlay=shortest=1:format=auto[brandbase]';
        } elseif (str_starts_with($background, 'image:') && $this->imageInput !== null) {
            // The customer's image, slowly zooming in (Ken Burns), darkened for the text.
            $parts[] = '['.$this->imageInput.':v]scale='.$w.':'.$h.':force_original_aspect_ratio=increase,crop='.$w.':'.$h.',setsar=1,loop=loop=-1:size=1:start=0,setpts=N/30/TB,trim=duration='.$d
                .",zoompan=z='1+0.0009*on':x='iw/2-(iw/zoom/2)':y='ih/2-(ih/zoom/2)':d=1:s=".$w.'x'.$h.':fps=30,eq=brightness=-0.12,drawbox=x=0:y=0:w=iw:h=ih:color=black@0.35:t=fill'.$ease.'[brandimage]';
            $parts[] = $tail.'[brandimage]overlay=shortest=1:format=auto[brandbase]';
        } else {
            $parts[] = $tail.'split=2[brandsharp][brandsoft]';
            $parts[] = '[brandsoft]gblur=sigma='.max(8, (int) round(min($w, $h) * 0.025)).',eq=brightness=-0.22:saturation=0.8,drawbox=x=0:y=0:w=iw:h=ih:color=black@0.45:t=fill'.$ease.'[brandblurred]';
            $parts[] = '[brandsharp][brandblurred]overlay=format=auto[brandbase]';
        }
        $parts[] = '[brandbase]vignette=PI/5,ass=outro-back.ass:fontsdir=fonts[brandbackdrop]';
        $backdrop = '[brandbackdrop]';
        if ($logo !== null && ($box = $card->logoBox())) {
            [$fadeStart, $fadeLength] = $card->logoFade();
            [$x, $y] = $card->logoMotion();
            $parts[] = $logo.'scale='.$box[0].':'.$box[1].',format=rgba,loop=loop=-1:size=1:start=0,setpts=N/30/TB,trim=duration='.($d + 0.5)
                .',fade=t=in:st='.$fadeStart.':d='.$fadeLength.':alpha=1[brandoutrologo]';
            $parts[] = $backdrop.'[brandoutrologo]overlay=x='.$x.':y='.$y.':eval=frame:shortest=0:eof_action=pass:format=auto[brandcardlogo]';
            $backdrop = '[brandcardlogo]';
        }
        $fadeOut = max(0, round($d - 0.45, 2));
        $parts[] = $backdrop.'ass=outro.ass:fontsdir=fonts'.($card->grain() ? ',noise=alls=6:allf=t' : '').',fade=t=out:st='.$fadeOut.':d=0.45,format=yuv420p,setsar=1[brandoutro]';
        $sound = $card->sound();
        $parts[] = ($sound ?? 'anullsrc=r=48000:cl=stereo,atrim=duration='.$d).',aformat=sample_fmts=fltp:sample_rates=48000:channel_layouts=stereo,afade=t=out:st='.$fadeOut.':d=0.45[brandsilence]';

        return $parts;
    }

    /** Only the picture (when the sound is mapped straight from the source). */
    public function finishVideo(string $video): string
    {
        if (! $this->hasMark()) {
            return $video.'null[v]';
        }

        return implode(';', $this->markParts($video, $this->logoInput !== null ? '['.$this->logoInput.':v]' : null, '[v]'));
    }

    /** @return list<string> graph parts that draw the mark on $video and output $out */
    private function markParts(string $video, ?string $logo, string $out): array
    {
        if ($logo === null) {
            return [$video.'ass=brand.ass:fontsdir=fonts'.$out];
        }
        [$lw, $lh] = $this->markSize();
        [$x, $y] = $this->markPosition($lw, $lh);

        return [$logo.'scale='.$lw.':'.$lh.',format=rgba,colorchannelmixer=aa='.round($this->opacity, 2).'[brandmark]',
            $video.'[brandmark]overlay=x='.$x.':y='.$y.':eval='.($this->mark === 'moving' ? 'frame' : 'init').':format=auto'.$out];
    }

    /** Subtitle script for a channel-name mark (libass shapes Burmese and Thai correctly). */
    public function markScript(float $duration): string
    {
        ['w' => $w, 'h' => $h] = $this->frame;
        $short = min($w, $h);
        $center = $this->mark === 'center';
        $size = (int) round($short * ($center ? ['s' => 0.09, 'm' => 0.12, 'l' => 0.16] : ['s' => 0.035, 'm' => 0.045, 'l' => 0.06])[$this->size]);
        $alpha = sprintf('%02X', (int) round((1 - $this->opacity) * 255));
        $text = self::assText((string) $this->text);
        $script = $this->assHeader($w, $h).'Style: Brand,Padauk,'.$size.',&H00FFFFFF,&H000000FF,&H00101010,&H64000000,-1,0,0,0,100,100,0,0,1,'.max(1, (int) round($size * 0.06)).',1,5,0,0,0,1'."\n\n[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n";
        $windows = $this->mark === 'moving' ? $this->hopWindows($duration) : [[0.0, $duration, $this->corner]];
        foreach ($windows as [$start, $end, $corner]) {
            [$x, $y, $align] = $center ? [(int) round($w / 2), (int) round($h / 2), 5] : $this->textAnchor($corner);
            $script .= 'Dialogue: 0,'.self::assTime($start).','.self::assTime($end).',Brand,,0,0,0,,{\an'.$align.'\pos('.$x.','.$y.')\alpha&H'.$alpha.'&}'.$text."\n";
        }

        return $script;
    }

    /** The animated end card for this export's frame size. */
    public function card(): OutroCard
    {
        return $this->card ??= new OutroCard($this->outroDesign, $this->frame['w'], $this->frame['h'], $this->logo !== null ? $this->logoSize : null,
            trim((string) $this->text), $this->locale, $this->labels, $this->font);
    }

    private ?OutroCard $card = null;

    /** @return list<array{0: float, 1: float, 2: string}> */
    public function hopWindows(float $duration): array
    {
        $start = array_search($this->corner, self::HOPS, true);
        $windows = [];
        for ($i = 0, $t = 0.0; $t < $duration; $i++, $t += self::HOP_SECONDS) {
            $windows[] = [$t, min($duration, $t + self::HOP_SECONDS), self::HOPS[((int) $start + $i) % 4]];
        }

        return $windows;
    }

    /** @return array{0: int, 1: int} logo width and height in the frame */
    public function markSize(): array
    {
        ['w' => $w, 'h' => $h] = $this->frame;
        $short = min($w, $h);
        if ($this->mark === 'center') {
            return $this->fit((int) round($short * ['s' => 0.22, 'm' => 0.32, 'l' => 0.42][$this->size]), (int) round($w * 0.8));
        }
        $box = (int) round($short * ['s' => 0.07, 'm' => 0.10, 'l' => 0.14][$this->size]);

        return $this->fit($box, (int) round($box * 2.6));
    }

    /** @return array{0: string, 1: string} overlay x and y (expressions for the moving mark) */
    public function markPosition(int $lw, int $lh): array
    {
        ['w' => $w, 'h' => $h] = $this->frame;
        if ($this->mark === 'center') {
            return [(string) intdiv($w - $lw, 2), (string) intdiv($h - $lh, 2)];
        }
        if ($this->mark !== 'moving') {
            return $this->cornerXY($this->corner, $lw, $lh);
        }
        $cycle = self::HOP_SECONDS * 4;
        $start = (int) array_search($this->corner, self::HOPS, true);
        $order = array_map(fn (int $i): array => $this->cornerXY(self::HOPS[($start + $i) % 4], $lw, $lh), range(0, 3));
        $pick = fn (int $axis): string => "'if(lt(mod(t,{$cycle}),".self::HOP_SECONDS.'),'.$order[0][$axis].',if(lt(mod(t,'.$cycle.'),'.(self::HOP_SECONDS * 2).'),'.$order[1][$axis]
            .',if(lt(mod(t,'.$cycle.'),'.(self::HOP_SECONDS * 3).'),'.$order[2][$axis].','.$order[3][$axis].")))'";

        return [$pick(0), $pick(1)];
    }

    /** @return array{0: string, 1: string} */
    private function cornerXY(string $corner, int $lw, int $lh): array
    {
        ['w' => $w, 'h' => $h, 'margin' => $m, 'top' => $top, 'bottom' => $bottom] = $this->frame;
        $x = str_ends_with($corner, 'l') ? $m : $w - $lw - $m;
        $y = str_starts_with($corner, 't') ? $m + $top : $h - $lh - $m - $bottom;

        return [(string) max(0, $x), (string) max(0, $y)];
    }

    /** @return array{0: int, 1: int, 2: int} x, y and ASS alignment of a corner text mark */
    private function textAnchor(string $corner): array
    {
        ['w' => $w, 'h' => $h, 'margin' => $m, 'top' => $top, 'bottom' => $bottom] = $this->frame;

        return match ($corner) {
            'tl' => [$m, $m + $top, 7], 'tr' => [$w - $m, $m + $top, 9],
            'bl' => [$m, $h - $m - $bottom, 1], default => [$w - $m, $h - $m - $bottom, 3],
        };
    }

    /** @return array{0: int, 1: int} even size that fits the logo inside height $box and width $maxWidth */
    private function fit(int $box, int $maxWidth): array
    {
        [$lw, $lh] = $this->logoSize ?? [1, 1];
        $scale = min($box / max(1, $lh), $maxWidth / max(1, $lw));

        return [max(2, (int) (round($lw * $scale / 2) * 2)), max(2, (int) (round($lh * $scale / 2) * 2))];
    }

    private function assHeader(int $w, int $h): string
    {
        return "[Script Info]\nScriptType: v4.00+\nPlayResX: {$w}\nPlayResY: {$h}\nWrapStyle: 2\nScaledBorderAndShadow: yes\n\n[V4+ Styles]\n"
            ."Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\n";
    }

    private static function assText(string $text): string
    {
        return str_replace(['\\', '{', '}'], ['＼', '｛', '｝'], trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text)));
    }

    private static function assTime(float $seconds): string
    {
        $ticks = (int) round($seconds * 100);

        return sprintf('%d:%02d:%02d.%02d', intdiv($ticks, 360000), intdiv($ticks, 6000) % 60, intdiv($ticks, 100) % 60, $ticks % 100);
    }
}
