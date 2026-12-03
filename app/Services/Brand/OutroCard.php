<?php

namespace App\Services\Brand;

/**
 * The animated end card (3 s) shown after the video: the last frame blurred as the background,
 * the logo (or a monogram) coming in, the channel name and follow line, and Like / Follow pill
 * buttons that pop in and get "tapped". Text, shapes and motion are libass scripts (Burmese and
 * Thai are shaped correctly); the logo is an ffmpeg overlay moving with expressions of t.
 *
 * Styles: pop (bouncy, default) · glow (soft light, focus-in) · slide (sweeps in from the sides)
 * · minimal (calm fades, no buttons).
 */
final class OutroCard
{
    public const STYLES = ['pop', 'glow', 'slide', 'minimal'];

    public const SECONDS = 3.0;

    /** When the Like and Follow buttons are tapped (seconds from the card's start). */
    public const LIKE_TAP = 2.15;

    public const FOLLOW_TAP = 2.45;

    private const RED = '#FF3B5C';

    private int $short;

    private bool $vertical;

    /** @var array{0: int, 1: int, 2: int, 3: int}|null logo width, height, x, y */
    private ?array $logo = null;

    /** @param  array{0: int, 1: int}|null  $logoSize */
    public function __construct(
        public readonly string $style,
        private int $w,
        private int $h,
        ?array $logoSize,
        private string $name,
        private string $line,
        private string $like,
        private string $follow,
        private string $accent,
        private ?string $font = null,
    ) {
        $this->short = min($w, $h);
        $this->vertical = $h > $w;
        if ($logoSize) {
            [$lw, $lh] = $this->fit($logoSize, (int) round($this->short * ($this->style === 'minimal' ? 0.2 : 0.24)), (int) round($w * 0.62));
            $this->logo = [$lw, $lh, intdiv($w - $lw, 2), (int) round($this->markCenter() - $lh / 2)];
        }
    }

    /** @return array{0: int, 1: int, 2: int, 3: int}|null */
    public function logoBox(): ?array
    {
        return $this->logo;
    }

    /** Overlay x/y expressions (t = seconds into the card) that bring the logo in. */
    public function logoMotion(): array
    {
        [, , $x, $y] = $this->logo ?? [0, 0, 0, 0];
        $ease = fn (float $start, float $length): string => 'pow(max(0,1-(t-'.$start.')/'.$length.'),3)';

        return match ($this->style) {
            'slide' => ["'".$x.'-'.round($this->w * 0.4).'*'.$ease(0.1, 0.5)."'", (string) $y],
            'pop' => [(string) $x, "'".$y.'+'.round($this->short * 0.06).'*'.$ease(0.15, 0.55)."'"],
            default => [(string) $x, (string) $y],
        };
    }

    /** Fade-in of the logo: start and length in seconds. */
    public function logoFade(): array
    {
        return match ($this->style) {
            'glow' => [0.1, 0.8], 'minimal' => [0.1, 0.6], default => [0.15, 0.4],
        };
    }

    /** Shapes drawn behind the logo. */
    public function back(): string
    {
        $script = $this->header();
        [$cx, $cy] = [intdiv($this->w, 2), (int) round($this->markCenter())];
        [$bw, $bh] = $this->logo ? [$this->logo[0], $this->logo[1]] : [(int) round($this->short * 0.22), (int) round($this->short * 0.22)];
        $pad = (int) round($this->short * 0.035);
        $end = self::SECONDS + 1;
        if ($this->style === 'pop') {
            $plate = $this->roundedRect($bw + 2 * $pad, $bh + 2 * $pad, (int) min($pad * 1.6, ($bh + 2 * $pad) / 2));
            $script .= $this->event(0, 0.12, $end, '\an5\pos('.$cx.','.$cy.')\bord'.max(2, (int) round($this->short * 0.006)).'\3c'.$this->bgr($this->accent).'\1c&HFFFFFF&\1a&HD8&\fscx0\fscy0\t(0,300,\fscx108\fscy108)\t(300,450,\fscx100\fscy100)\p1', $plate);
        } elseif ($this->style === 'glow') {
            $r = (int) round(max($bw, $bh) * 0.75 + $pad);
            $script .= $this->event(0, 0, $end, '\an5\pos('.$cx.','.$cy.')\1c'.$this->bgr($this->accent).'\blur'.round($this->short * 0.05).'\alpha&HFF&\t(0,700,\alpha&H70&)\t(700,1500,\alpha&HA0&)\t(1500,2300,\alpha&H70&)\t(2300,3000,\alpha&HA0&)\p1', $this->roundedRect(2 * $r, 2 * $r, $r));
        } elseif ($this->style === 'slide') {
            $barW = (int) round(min($this->w * 0.5, max($bw * 1.4, $this->short * 0.4)));
            $barH = max(4, (int) round($this->short * 0.01));
            $y = (int) round($cy + $bh / 2 + $pad);
            $script .= $this->event(0, 0.35, $end, '\an4\pos('.($cx - intdiv($barW, 2)).','.$y.')\1c'.$this->bgr($this->accent).'\fscx0\t(0,450,\fscx100)\p1', $this->roundedRect($barW, $barH, intdiv($barH, 2)));
        }

        return $script;
    }

    /** Monogram (no logo), channel name, follow line and the Like / Follow buttons. */
    public function front(): string
    {
        $script = $this->header();
        $cx = intdiv($this->w, 2);
        $end = self::SECONDS + 1;
        $s = $this->short;
        if (! $this->logo) {
            $r = (int) round($s * 0.11);
            $cy = (int) round($this->markCenter());
            $letter = mb_strtoupper(mb_substr(ltrim($this->name, '@#'), 0, 1)) ?: 'Z';
            $in = $this->entrance('mark');
            $script .= $this->event(1, 0.12, $end, '\an5\pos('.$cx.','.$cy.')\1c'.$this->bgr($this->accent).$in.'\p1', $this->roundedRect(2 * $r, 2 * $r, $r));
            $script .= $this->event(2, 0.12, $end, '\an5\pos('.$cx.','.$cy.')\fs'.round($r * 1.15).'\b1\1c&H111111&'.$in, self::text($letter));
        }
        $y = $this->markBottom() + $s * 0.095;
        if ($this->name !== '') {
            $script .= $this->event(1, 0.55, $end, '\an5\pos('.$cx.','.round($y).')\fs'.round($s * 0.078).'\b1'.$this->entrance('name', $cx, (int) round($y)), self::text($this->name));
            $y += $s * 0.088;
        }
        if ($this->line !== '') {
            $script .= $this->event(1, 0.8, $end, '\an5\pos('.$cx.','.round($y).')\fs'.round($s * 0.05).'\1c'.$this->bgr($this->style === 'minimal' ? '#E5E7EB' : $this->accent).$this->entrance('line', $cx, (int) round($y)), self::text($this->line));
            $y += $s * 0.05;
        }
        if ($this->style !== 'minimal') {
            $script .= $this->buttons((int) round($y + $s * 0.09));
        }

        return $script;
    }

    /**
     * Soft chime as the logo arrives and a light tap when Like is pressed (none for minimal).
     * Returns a filter source producing exactly SECONDS of 48 kHz stereo, or null.
     */
    public function sound(): ?string
    {
        if ($this->style === 'minimal') {
            return null;
        }
        $chime = '0.14*sin(2*PI*880*t)*exp(-5*t)+0.09*sin(2*PI*1318.5*t)*exp(-6*t)';
        $tap = '0.12*sin(2*PI*1760*t)*exp(-35*t)';
        $d = self::SECONDS;
        $delay = (int) round(self::LIKE_TAP * 1000);

        return "aevalsrc=exprs='".$chime.'|'.$chime."':s=48000:c=stereo:d=".$d.',adelay=150|150[brandchime];'
            ."aevalsrc=exprs='".$tap.'|'.$tap."':s=48000:c=stereo:d=0.4,adelay=".$delay.'|'.$delay.'[brandtap];'
            // Mixed onto exactly $d seconds of silence, so the card's sound always ends with it.
            .'anullsrc=r=48000:cl=stereo,atrim=duration='.$d.'[brandquiet];'
            .'[brandquiet][brandchime][brandtap]amix=inputs=3:normalize=0:duration=first';
    }

    private function buttons(int $cy): string
    {
        $s = $this->short;
        $height = (int) round($s * 0.105);
        $font = (int) round($s * 0.047);
        $icon = (int) round($s * 0.044);
        $pad = (int) round($height * 0.42);
        $gap = (int) round($s * 0.012);
        $widths = [];
        foreach ([$this->like, $this->follow] as $label) {
            $widths[] = $pad + $icon + $gap + $this->measure($label, $font) + $pad;
        }
        $space = (int) round($s * 0.03);
        $left = intdiv($this->w - array_sum($widths) - $space, 2);
        $script = '';
        $end = self::SECONDS + 1;
        foreach ([['like', $this->like, 1.2, self::LIKE_TAP], ['follow', $this->follow, 1.4, self::FOLLOW_TAP]] as $i => [$kind, $label, $start, $tapAt]) {
            $w = $widths[$i];
            $x = $left + ($i === 1 ? $widths[0] + $space : 0);
            $center = $x + intdiv($w, 2);
            $tap = (int) round(($tapAt - $start) * 1000);
            [$in, $pulse] = [$this->entrance('button'), '\t('.$tap.','.($tap + 90).',\fscx90\fscy90)\t('.($tap + 90).','.($tap + 240).',\fscx104\fscy104)\t('.($tap + 240).','.($tap + 340).',\fscx100\fscy100)'];
            $filled = $kind === 'follow';
            $fill = $this->style === 'glow' ? '\1a&HFF&\bord'.max(2, (int) round($s * 0.005)).'\3c'.$this->bgr($filled ? $this->accent : '#FFFFFF') : '\1c'.$this->bgr($filled ? $this->accent : '#FFFFFF').'\bord0';
            $script .= $this->event(3, $start, $end, '\an5\pos('.$center.','.$cy.')'.$fill.$in.$pulse.'\p1', $this->roundedRect($w, $height, intdiv($height, 2)));
            $iconX = $x + $pad + intdiv($icon, 2);
            $ink = $this->style === 'glow' ? '#FFFFFF' : '#141414';
            if ($kind === 'like') {
                // The heart fills red when Like is tapped.
                $script .= $this->event(4, $start, $end, '\an5\pos('.$iconX.','.$cy.')\1c'.$this->bgr($ink).$in.$pulse.'\t('.$tap.','.($tap + 150).',\1c'.$this->bgr(self::RED).')\p1', $this->heart($icon));
                $ripple = (int) round($height * 0.6);
                $script .= $this->event(2, $tapAt, $tapAt + 0.65, '\an5\pos('.$iconX.','.$cy.')\1a&HFF&\bord'.max(2, (int) round($s * 0.004)).'\3c'.$this->bgr(self::RED).'\t(0,650,\fscx260\fscy260\3a&HFF&)\p1', $this->roundedRect(2 * $ripple, 2 * $ripple, $ripple));
            } else {
                $script .= $this->event(4, $start, $end, '\an5\pos('.$iconX.','.$cy.')\1c'.$this->bgr($ink).$in.$pulse.'\p1', $this->plus($icon));
            }
            $textX = $iconX + intdiv($icon, 2) + $gap + intdiv($this->measure($label, $font), 2);
            $script .= $this->event(4, $start, $end, '\an5\pos('.$textX.','.$cy.')\fs'.$font.'\b1\1c'.$this->bgr($ink).$in.$pulse, self::text($label));
        }

        return $script;
    }

    /** Entrance tags for a part of the card in the chosen style. */
    private function entrance(string $part, int $x = 0, int $y = 0): string
    {
        $rise = (int) round($this->short * 0.04);

        return match ([$this->style, $part]) {
            ['pop', 'mark'], ['pop', 'button'], ['slide', 'mark'] => '\fscx0\fscy0\t(0,240,\fscx112\fscy112)\t(240,380,\fscx100\fscy100)',
            ['glow', 'mark'], ['glow', 'button'] => '\fad(400,0)\blur8\t(0,450,\blur0)',
            ['glow', 'name'], ['glow', 'line'] => '\fad(450,0)\blur12\fscx108\fscy108\t(0,550,\blur0\fscx100\fscy100)',
            ['slide', 'name'] => '\fad(150,0)\move('.($x + (int) round($this->w * 0.35)).','.$y.','.$x.','.$y.',0,380)',
            ['slide', 'line'] => '\fad(150,0)\move('.($x - (int) round($this->w * 0.35)).','.$y.','.$x.','.$y.',0,380)',
            ['slide', 'button'] => '\fad(150,0)\fscy0\t(0,260,\fscy100)',
            ['pop', 'name'], ['pop', 'line'] => '\fad(250,0)\move('.$x.','.($y + $rise).','.$x.','.$y.',0,350)',
            default => '\fad(400,0)',
        };
    }

    private function markCenter(): float
    {
        return $this->h * ($this->vertical ? 0.36 : 0.28);
    }

    private function markBottom(): float
    {
        $half = $this->logo ? $this->logo[1] / 2 : $this->short * 0.11;

        return $this->markCenter() + $half + ($this->style === 'pop' ? $this->short * 0.035 : 0);
    }

    /** @return array{0: int, 1: int} */
    private function fit(array $size, int $box, int $maxWidth): array
    {
        [$lw, $lh] = $size;
        $scale = min($box / max(1, $lh), $maxWidth / max(1, $lw));

        return [max(2, (int) (round($lw * $scale / 2) * 2)), max(2, (int) (round($lh * $scale / 2) * 2))];
    }

    /** Width of a label in pixels at the given ASS font size. */
    private function measure(string $text, int $size): int
    {
        if ($this->font && is_file($this->font) && function_exists('imagettfbbox')) {
            $box = @imagettfbbox($size * 0.75, 0, $this->font, $text);
            if (is_array($box)) {
                return (int) ceil(abs($box[2] - $box[0]) * 1.08);
            }
        }

        return (int) ceil(mb_strlen($text) * $size * 0.62);
    }

    private function header(): string
    {
        return "[Script Info]\nScriptType: v4.00+\nPlayResX: {$this->w}\nPlayResY: {$this->h}\nWrapStyle: 2\nScaledBorderAndShadow: yes\n\n[V4+ Styles]\n"
            ."Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\n"
            .'Style: Card,Padauk,'.round($this->short * 0.05).',&H00FFFFFF,&H000000FF,&H00101010,&H90000000,0,0,0,0,100,100,0,0,1,0,'.max(1, (int) round($this->short * 0.003)).",5,0,0,0,1\n\n"
            ."[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n";
    }

    private function event(int $layer, float $start, float $end, string $tags, string $text): string
    {
        return 'Dialogue: '.$layer.','.self::time($start).','.self::time($end).',Card,,0,0,0,,{'.$tags.'}'.$text."\n";
    }

    /** Rounded rectangle path (w × h, corner radius r) for ASS drawing mode. */
    private function roundedRect(int $w, int $h, int $r): string
    {
        $r = max(0, min($r, intdiv($w, 2), intdiv($h, 2)));
        $k = round($r * 0.4477, 1);

        return "m $r 0 l ".($w - $r).' 0 b '.($w - $k)." 0 $w $k $w $r l $w ".($h - $r)." b $w ".($h - $k).' '.($w - $k)." $h ".($w - $r)." $h l $r $h b $k $h 0 ".($h - $k).' 0 '.($h - $r)." l 0 $r b 0 $k $k 0 $r 0";
    }

    private function heart(int $size): string
    {
        $p = fn (float $v): string => (string) round($v * $size / 100, 1);

        return 'm '.$p(50).' '.$p(92).' b '.$p(15).' '.$p(66).' 0 '.$p(46).' 0 '.$p(28).' b 0 '.$p(12).' '.$p(12).' 0 '.$p(27).' 0 b '.$p(38).' 0 '.$p(46).' '.$p(7).' '.$p(50).' '.$p(15)
            .' b '.$p(54).' '.$p(7).' '.$p(62).' 0 '.$p(73).' 0 b '.$p(88).' 0 '.$p(100).' '.$p(12).' '.$p(100).' '.$p(28).' b '.$p(100).' '.$p(46).' '.$p(85).' '.$p(66).' '.$p(50).' '.$p(92);
    }

    private function plus(int $size): string
    {
        $a = round($size * 0.38, 1);
        $b = round($size * 0.62, 1);

        return "m $a 0 l $b 0 l $b $a l $size $a l $size $b l $b $b l $b $size l $a $size l $a $b l 0 $b l 0 $a l $a $a";
    }

    private function bgr(string $hex): string
    {
        $hex = ltrim($hex, '#');

        return '&H'.strtoupper(substr($hex, 4, 2).substr($hex, 2, 2).substr($hex, 0, 2)).'&';
    }

    private static function text(string $text): string
    {
        return str_replace(['\\', '{', '}'], ['＼', '｛', '｝'], trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text)));
    }

    private static function time(float $seconds): string
    {
        $ticks = (int) round($seconds * 100);

        return sprintf('%d:%02d:%02d.%02d', intdiv($ticks, 360000), intdiv($ticks, 6000) % 60, intdiv($ticks, 100) % 60, $ticks % 100);
    }
}
