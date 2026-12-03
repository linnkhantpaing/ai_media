<?php

namespace App\Services\Brand;

/**
 * The animated end card after the video, drawn from a template design (OutroTemplates):
 * headline, subline, channel name, logo (or monogram) and up to two Like / Follow / Subscribe /
 * Share buttons, with the template's motion — letterbox bars and a gold shine (cinematic),
 * particles converging and bursting (sparkle), neon flicker (neon), RGB glitch and a tapping
 * cursor (glitch), a drawn line and words fading up (elegant), a turning ring of dots (coming
 * soon), a filling progress bar and play icon (next episode).
 *
 * Text, shapes and motion are libass scripts (Burmese and Thai are shaped correctly; letter
 * animations go word by word for those scripts so syllables are never split). The logo is an
 * ffmpeg overlay moving with expressions of t. Elements are stacked vertically and scaled down
 * together when a long headline or a landscape frame would not fit.
 */
final class OutroCard
{
    private const RED = '#FF3B5C';

    private int $s;

    private float $unit = 1.0;

    private array $design;

    private string $headline;

    private string $subline;

    /** @var array<string, array{y: int, h: int, f: int}> */
    private array $at = [];

    /** @var array{0: int, 1: int, 2: int, 3: int}|null logo width, height, x, y */
    private ?array $logo = null;

    /** @param  array{0: int, 1: int}|null  $logoSize */
    public function __construct(array $design, private int $w, private int $h, ?array $logoSize, private string $name, private string $locale = 'en',
        private array $labels = [], private ?string $font = null)
    {
        $this->design = OutroTemplates::normalize($design);
        $this->s = min($w, $h);
        $this->headline = OutroTemplates::text($this->design, 'headline', $locale);
        $this->subline = OutroTemplates::text($this->design, 'subline', $locale);
        $this->layout($logoSize);
    }

    public function template(): string
    {
        return $this->design['template'];
    }

    public function seconds(): float
    {
        return (float) $this->design['duration'];
    }

    public function background(): string
    {
        return $this->design['background'];
    }

    public function grain(): bool
    {
        return in_array($this->template(), ['cinematic', 'coming_soon'], true);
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
        $start = $this->time('logo');
        $ease = fn (float $length): string => 'pow(max(0,1-(t-'.$start.')/'.$length.'),3)';

        return match ($this->template()) {
            'glitch' => ["'".$x.'+if(lt(t,'.($start + 0.6).'),'.round($this->s * 0.02).'*sin(t*97)*gt(sin(t*41),0),0)'."'", (string) $y],
            'sparkle', 'elegant', 'next_episode' => [(string) $x, "'".$y.'+'.round($this->s * 0.05).'*'.$ease(0.6)."'"],
            default => [(string) $x, (string) $y],
        };
    }

    /** @return array{0: float, 1: float} logo fade-in start and length */
    public function logoFade(): array
    {
        return [$this->time('logo'), match ($this->template()) {
            'cinematic', 'elegant' => 0.8, 'glitch' => 0.15, default => 0.45
        }];
    }

    /** Layer behind the logo. */
    public function back(): string
    {
        $script = $this->header();
        $cx = intdiv($this->w, 2);
        $end = $this->seconds() + 1;
        $accent = $this->design['accent'];
        $markY = $this->at['logo']['y'];
        $markH = $this->at['logo']['h'];
        switch ($this->template()) {
            case 'cinematic':
                $bar = (int) round($this->h * 0.11);
                $script .= $this->event(0, 0, $end, '\an7\move(0,'.(-$bar).',0,0,0,600)\1c&H000000&\bord0\shad0\p1', $this->rect($this->w, $bar));
                $script .= $this->event(0, 0, $end, '\an7\move(0,'.$this->h.',0,'.($this->h - $bar).',0,600)\1c&H000000&\bord0\shad0\p1', $this->rect($this->w, $bar));
                break;
            case 'sparkle':
                // Particles drawn in from outside, gathering where the logo appears.
                mt_srand(7);
                for ($i = 0; $i < 28; $i++) {
                    $angle = $i / 28 * 2 * M_PI + mt_rand(0, 40) / 100;
                    $r = $this->s * (0.42 + mt_rand(0, 25) / 100);
                    $dot = max(3, (int) round($this->s * (0.006 + mt_rand(0, 8) / 1000)));
                    $from = [(int) round($cx + cos($angle) * $r), (int) round($markY + sin($angle) * $r * 0.8)];
                    $delay = mt_rand(0, 180);
                    $script .= $this->event(0, 0, 0.75, '\an5\move('.$from[0].','.$from[1].','.$cx.','.$markY.','.$delay.',650)\1c'.$this->bgr($i % 3 === 0 ? '#FFFFFF' : $accent).'\bord0\shad0\blur1\fad(200,120)\p1', $this->circle($dot));
                }
                $glow = (int) round(max($markH, $this->s * 0.18) * 0.9);
                $script .= $this->event(0, 0.5, $end, '\an5\pos('.$cx.','.$markY.')\1c'.$this->bgr($accent).'\bord0\shad0\blur'.round($this->s * 0.05).'\alpha&HFF&\t(0,250,\alpha&H90&)\t(250,900,\alpha&HC8&)\p1', $this->circle($glow));
                break;
            case 'neon':
                $glow = (int) round(max($markH, $this->s * 0.14) * 0.85);
                $script .= $this->event(0, 0.3, $end, '\an5\pos('.$cx.','.$markY.')\1c'.$this->bgr($accent).'\bord0\shad0\blur'.round($this->s * 0.06).$this->flicker('\alpha&HB0&').'\p1', $this->circle($glow));
                break;
            case 'coming_soon':
                // A ring of dots turning around the logo.
                $r = (int) round(max($markH * 0.75, $this->s * 0.11));
                $dot = max(3, (int) round($this->s * 0.008));
                $path = '';
                for ($i = 0; $i < 24; $i++) {
                    $a = $i / 24 * 2 * M_PI;
                    $path .= $this->circle($dot, (int) round($r + cos($a) * $r), (int) round($r + sin($a) * $r)).' ';
                }
                $script .= $this->event(0, 0.2, $end, '\an7\pos('.($cx - $r - $dot).','.($markY - $r - $dot).')\org('.$cx.','.$markY.')\1c'.$this->bgr($accent).'\bord0\shad0\fad(500,0)\t(0,'.(int) ($end * 1000).',\frz-200)\p1', trim($path));
                $script .= $this->event(0, 0.2, $end, '\an5\pos('.$cx.','.$markY.')\1c'.$this->bgr($accent).'\bord0\shad0\blur'.round($this->s * 0.04).'\alpha&HFF&\t(0,600,\alpha&HB8&)\p1', $this->circle((int) round($r * 0.9)));
                break;
        }

        return $script;
    }

    /** Layer in front of the logo: monogram, texts, decorations and buttons. */
    public function front(): string
    {
        $script = $this->header();
        $cx = intdiv($this->w, 2);
        $end = $this->seconds() + 1;
        $accent = $this->design['accent'];
        $ink = $this->design['text'];
        if (! $this->logo) {
            $r = intdiv($this->at['logo']['h'], 2);
            $letter = mb_strtoupper(mb_substr(ltrim($this->name, '@#'), 0, 1)) ?: 'Z';
            $in = $this->template() === 'neon' ? $this->flicker('') : '\fscx0\fscy0\t(0,260,\fscx110\fscy110)\t(260,400,\fscx100\fscy100)';
            $script .= $this->event(1, $this->time('logo'), $end, '\an5\pos('.$cx.','.$this->at['logo']['y'].')\1c'.$this->bgr($accent).'\bord0'.$in.'\p1', $this->circle($r));
            $script .= $this->event(2, $this->time('logo'), $end, '\an5\pos('.$cx.','.$this->at['logo']['y'].')\fs'.round($r * 1.1).'\b1\bord0\shad0\1c&H111111&'.$in, self::text($letter));
        }
        if ($this->template() === 'sparkle') {
            mt_srand(11);
            $t0 = $this->time('logo');
            for ($i = 0; $i < 34; $i++) {
                $angle = $i / 34 * 2 * M_PI + mt_rand(0, 30) / 100;
                $r = $this->s * (0.16 + mt_rand(0, 22) / 100);
                $to = [(int) round($cx + cos($angle) * $r), (int) round($this->at['logo']['y'] + sin($angle) * $r)];
                $size = max(3, (int) round($this->s * (0.006 + mt_rand(0, 9) / 1000)));
                $shape = $i % 4 === 0 ? $this->rect($size * 2, $size) : $this->circle($size);
                $script .= $this->event(3, $t0 + 0.02, $t0 + 1.2, '\an5\move('.$cx.','.$this->at['logo']['y'].','.$to[0].','.$to[1].',0,700)\1c'.$this->bgr($i % 3 === 0 ? '#FFFFFF' : ($i % 3 === 1 ? $accent : self::RED)).'\bord0\shad0\frz'.mt_rand(0, 360).'\t(0,1100,\frz'.mt_rand(200, 600).')\fad(0,450)\p1', $shape);
            }
        }
        $script .= $this->headlineEvents();
        if (isset($this->at['subline'])) {
            $color = in_array($this->template(), ['coming_soon', 'next_episode', 'sparkle'], true) ? $accent : '#D4D4D8';
            $script .= $this->event(5, $this->time('subline'), $end, '\an5\pos('.$cx.','.$this->at['subline']['y'].')\fs'.$this->at['subline']['f'].'\1c'.$this->bgr($color).$this->entrance('subline'), self::text($this->subline));
        }
        if (isset($this->at['name'])) {
            $script .= $this->event(5, $this->time('name'), $end, '\an5\pos('.$cx.','.$this->at['name']['y'].')\fs'.$this->at['name']['f'].'\b1\1c'.$this->bgr($ink).$this->entrance('name'), self::text($this->name));
        }
        if (isset($this->at['line'])) {
            $width = (int) round(min($this->w * 0.4, $this->s * 0.5));
            $height = max(2, (int) round($this->s * 0.004));
            $script .= $this->event(5, $this->time('line'), $end, '\an4\pos('.($cx - intdiv($width, 2)).','.$this->at['line']['y'].')\1c'.$this->bgr($accent).'\bord0\shad0\fscx0\t(0,700,\fscx100)\p1', $this->rect($width, $height));
        }
        if (isset($this->at['progress'])) {
            $script .= $this->progress();
        }
        if (isset($this->at['buttons'])) {
            $script .= $this->buttons();
        }

        return $script;
    }

    /**
     * Sound under the card: the template's (or chosen) effect and a light tap when a button is
     * pressed. A filter source producing exactly seconds() of 48 kHz stereo, or null for silence.
     */
    public function sound(): ?string
    {
        $kind = $this->design['sound'] === 'auto' ? OutroTemplates::TEMPLATES[$this->template()]['sound'] : $this->design['sound'];
        if ($kind === 'none') {
            return null;
        }
        $d = $this->seconds();
        $effect = match ($kind) {
            'boom' => "aevalsrc=exprs='0.5*sin(2*PI*52*t)*exp(-3.2*t)+0.18*sin(2*PI*104*t)*exp(-4*t)|0.5*sin(2*PI*52*t)*exp(-3.2*t)+0.18*sin(2*PI*104*t)*exp(-4*t)':s=48000:c=stereo:d=2.2",
            'whoosh' => 'anoisesrc=c=pink:r=48000:a=0.35:d=0.9,lowpass=f=2600,highpass=f=180,afade=t=in:d=0.45:curve=qsin,afade=t=out:st=0.45:d=0.45:curve=qsin,aformat=channel_layouts=stereo',
            default => "aevalsrc=exprs='0.14*sin(2*PI*880*t)*exp(-5*t)+0.09*sin(2*PI*1318.5*t)*exp(-6*t)|0.14*sin(2*PI*880*t)*exp(-5*t)+0.09*sin(2*PI*1318.5*t)*exp(-6*t)':s=48000:c=stereo:d=2.5",
        };
        $graph = $effect.',aformat=sample_fmts=fltp:sample_rates=48000:channel_layouts=stereo,adelay=120|120[brandfx];';
        $inputs = 2;
        $mix = '[brandquiet][brandfx]';
        if (isset($this->at['buttons'])) {
            $tap = '0.12*sin(2*PI*1760*t)*exp(-35*t)';
            $delay = (int) round($this->tapTime() * 1000);
            $graph .= "aevalsrc=exprs='".$tap.'|'.$tap."':s=48000:c=stereo:d=0.4,aformat=sample_fmts=fltp:sample_rates=48000:channel_layouts=stereo,adelay=".$delay.'|'.$delay.'[brandtap];';
            $mix .= '[brandtap]';
            $inputs = 3;
        }

        // Mixed onto exactly $d seconds of silence so the card's sound always ends with it.
        return $graph.'anullsrc=r=48000:cl=stereo,atrim=duration='.$d.'[brandquiet];'.$mix.'amix=inputs='.$inputs.':normalize=0:duration=first';
    }

    // ---- layout -------------------------------------------------------------------------

    private function layout(?array $logoSize): void
    {
        $t = $this->template();
        $s = $this->s;
        $order = match ($t) {
            'cinematic' => ['headline' => 0.12, 'subline' => 0.05, 'logo' => 0.1, 'name' => 0.042, 'buttons' => 0.085],
            'sparkle' => ['logo' => 0.2, 'name' => 0.044, 'headline' => 0.09, 'subline' => 0.048, 'buttons' => 0.095],
            'neon' => ['logo' => 0.13, 'headline' => 0.1, 'subline' => 0.048, 'name' => 0.044, 'buttons' => 0.09],
            'glitch' => ['logo' => 0.17, 'headline' => 0.09, 'subline' => 0.048, 'name' => 0.042, 'buttons' => 0.095],
            'elegant' => ['logo' => 0.12, 'headline' => 0.07, 'line' => 0.012, 'subline' => 0.046, 'name' => 0.044, 'buttons' => 0.08],
            'coming_soon' => ['logo' => 0.17, 'headline' => 0.11, 'subline' => 0.056, 'name' => 0.042, 'buttons' => 0.09],
            default => ['logo' => 0.11, 'headline' => 0.09, 'subline' => 0.05, 'progress' => 0.014, 'name' => 0.042, 'buttons' => 0.09],
        };
        if ($this->subline === '') {
            unset($order['subline']);
        }
        if ($this->name === '') {
            unset($order['name']);
        }
        if ($this->design['buttons'] === []) {
            unset($order['buttons']);
        }
        $heights = [];
        foreach ($order as $key => $size) {
            $heights[$key] = match ($key) {
                'logo' => $logoSize ? $this->fit($logoSize, (int) round($s * $size), (int) round($this->w * 0.5))[1] : (int) round($s * $size),
                'headline' => (int) round($s * $size * 1.2 * $this->headlineLines($s * $size)),
                'subline', 'name' => (int) round($s * $size * 1.35),
                default => (int) round($s * $size),
            };
        }
        $gap = $s * 0.032;
        $total = array_sum($heights) + $gap * (count($heights) - 1);
        $room = $this->h * ($t === 'cinematic' ? 0.7 : 0.8);
        $this->unit = min(1.0, $room / max(1, $total));
        $y = $this->h / 2 - $total * $this->unit / 2 - ($t === 'cinematic' ? 0 : $this->h * 0.02);
        foreach ($heights as $key => $height) {
            $height = (int) round($height * $this->unit);
            $this->at[$key] = ['y' => (int) round($y + $height / 2), 'h' => $height, 'f' => (int) round($s * $order[$key] * $this->unit)];
            $y += $height + $gap * $this->unit;
        }
        if ($logoSize) {
            [$lw, $lh] = $this->fit($logoSize, (int) round($s * $order['logo'] * $this->unit), (int) round($this->w * 0.5 * $this->unit));
            $this->logo = [$lw, $lh, intdiv($this->w - $lw, 2), (int) round($this->at['logo']['y'] - $lh / 2)];
        }
    }

    /** How many lines the headline needs at this size (two when it is wider than the frame allows). */
    private function headlineLines(float $size): int
    {
        return $this->measure($this->headline, (int) $size) > $this->w * 0.86 ? 2 : 1;
    }

    /** Start time (seconds) of each part. */
    private function time(string $part): float
    {
        $schedule = match ($this->template()) {
            'cinematic' => ['headline' => 0.45, 'subline' => 1.25, 'logo' => 1.5, 'name' => 1.75, 'buttons' => 1.95],
            'sparkle' => ['logo' => 0.62, 'name' => 0.85, 'headline' => 1.0, 'subline' => 1.45, 'buttons' => 1.65],
            'neon' => ['logo' => 0.3, 'headline' => 0.55, 'subline' => 1.3, 'name' => 1.45, 'buttons' => 1.65],
            'glitch' => ['logo' => 0.1, 'headline' => 0.45, 'subline' => 1.0, 'name' => 1.15, 'buttons' => 1.3],
            'elegant' => ['logo' => 0.15, 'headline' => 0.6, 'line' => 1.1, 'subline' => 1.35, 'name' => 1.5, 'buttons' => 1.75],
            'coming_soon' => ['logo' => 0.3, 'headline' => 0.6, 'subline' => 1.35, 'name' => 1.55, 'buttons' => 1.75],
            default => ['logo' => 0.2, 'headline' => 0.45, 'subline' => 0.95, 'progress' => 1.1, 'name' => 1.3, 'buttons' => 1.6],
        };

        return $schedule[$part] ?? 0.5;
    }

    private function tapTime(): float
    {
        return min($this->seconds() - 0.6, $this->time('buttons') + 0.75);
    }

    // ---- parts --------------------------------------------------------------------------

    private function headlineEvents(): string
    {
        $cx = intdiv($this->w, 2);
        $y = $this->at['headline']['y'];
        $size = $this->at['headline']['f'];
        $start = $this->time('headline');
        $end = $this->seconds() + 1;
        $ink = $this->bgr($this->design['text']);
        $accent = $this->design['accent'];
        $base = '\an5\pos('.$cx.','.$y.')\fs'.$size.'\b1\q0';
        $mode = $this->design['animation'] === 'auto' ? OutroTemplates::TEMPLATES[$this->template()]['animation'] : $this->design['animation'];
        $script = '';
        if ($mode === 'flicker') {
            // Neon tube: a blurred coloured glow under a bright core, both flickering on.
            $script .= $this->event(4, $start, $end, $base.'\1a&HFF&\bord'.max(3, (int) round($size * 0.09)).'\3c'.$this->bgr($accent).'\blur'.max(4, (int) round($size * 0.18)).$this->flicker(''), self::text($this->headline));
            $script .= $this->event(5, $start, $end, $base.'\1c&HFFFFFF&\bord'.max(1, (int) round($size * 0.03)).'\3c'.$this->bgr($accent).'\blur1'.$this->flicker(''), self::text($this->headline));

            return $script;
        }
        if ($mode === 'glitch') {
            $jitter = max(3, (int) round($size * 0.08));
            foreach ([['#FF2D55', -$jitter], ['#00E5FF', $jitter]] as $i => [$color, $dx]) {
                $script .= $this->event(4, $start, $start + 0.75, '\an5\move('.($cx + $dx).','.($y - intdiv($dx, 2)).','.$cx.','.$y.',0,700)\fs'.$size.'\b1\q0\1c'.$this->bgr($color).'\bord0\shad0\alpha&H40&\fad(0,250)'.$this->clipFlash($y, $size, $i), self::text($this->headline));
            }
            $script .= $this->event(5, $start + 0.05, $end, $base.'\1c'.$ink.'\fad(80,0)'.$this->clipFlash($y, $size, 2), self::text($this->headline));

            return $script;
        }
        [$tags, $text] = $this->animate($this->headline, $mode, $cx, $y);
        $script .= $this->event(5, $start, $end, $base.'\1c'.$ink.$tags, $text);
        if (in_array($this->template(), ['cinematic', 'coming_soon'], true)) {
            // A narrow band of light sweeping across the headline once it has settled.
            $band = (int) round($size * 0.9);
            $from = (int) round($cx - $this->w * 0.45);
            $to = (int) round($cx + $this->w * 0.45);
            $sweep = $mode === 'tracking' ? 900 : 600;
            $script .= $this->event(6, $start, $end, $base.'\1c'.$this->bgr($accent).'\bord0\shad0\blur2'.$tags.'\clip('.$from.',0,'.($from + $band).','.$this->h.')\t('.$sweep.','.($sweep + 900).',\clip('.$to.',0,'.($to + $band).','.$this->h.'))', $text);
        }

        return $script;
    }

    /**
     * Headline animation: event-level tags and the text (with inline per-letter or per-word
     * tags). Letters are used for Latin text only; other scripts animate word by word.
     *
     * @return array{0: string, 1: string}
     */
    private function animate(string $text, string $mode, int $x, int $y): array
    {
        $pieces = $this->pieces($text, in_array($mode, ['letters', 'typewriter'], true));
        $inline = function (callable $tag, int $step) use ($pieces): string {
            $out = '';
            foreach ($pieces as $i => $piece) {
                $out .= '{'.$tag($i * $step).'}'.self::text($piece, false);
            }

            return $out;
        };
        $latin = ! preg_match('/[\x{0E00}-\x{0E7F}\x{1000}-\x{109F}\x{AA60}-\x{AA7F}]/u', $text);
        $left = (int) round($x - $this->w * 0.46);
        $right = (int) round($x + $this->w * 0.46);

        return match ($mode) {
            'letters' => ['', $inline(fn (int $a): string => '\alpha&HFF&\fscy0\t('.$a.','.($a + 170).',\alpha&H00&\fscy125)\t('.($a + 170).','.($a + 300).',\fscy100)', $latin ? 45 : 120)],
            'words' => ['', $inline(fn (int $a): string => '\alpha&HFF&\blur10\t('.$a.','.($a + 450).',\alpha&H00&\blur0)', 170)],
            'typewriter' => ['', $inline(fn (int $a): string => '\alpha&HFF&\t('.$a.','.($a + 1).',\alpha&H00&)', $latin ? 55 : 150)],
            'tracking' => ['\fsp'.round($this->s * 0.035).'\t(0,1100,0.6,\fsp0)\fad(600,0)\blur6\t(0,700,\blur0)', self::text($text)],
            'wipe' => ['\clip('.$left.',0,'.$left.','.$this->h.')\t(0,650,\clip('.$left.',0,'.$right.','.$this->h.'))', self::text($text)],
            default => ['\fad(450,0)\move('.$x.','.($y + (int) round($this->s * 0.03)).','.$x.','.$y.',0,500)', self::text($text)],
        };
    }

    /** @return list<string> letters (Latin, when $letters) or words with their spaces */
    private function pieces(string $text, bool $letters): array
    {
        $latin = ! preg_match('/[\x{0E00}-\x{0E7F}\x{1000}-\x{109F}\x{AA60}-\x{AA7F}]/u', $text);
        if ($letters && $latin) {
            return preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [$text];
        }

        return preg_split('/(?<=\s)/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [$text];
    }

    private function entrance(string $part): string
    {
        $rise = (int) round($this->s * 0.025);
        $cx = intdiv($this->w, 2);
        $y = $this->at[$part]['y'] ?? 0;

        return match ($this->template()) {
            'neon' => $this->flicker(''),
            'glitch' => '\fad(60,0)'.$this->clipFlash($y, $this->at[$part]['f'] ?? 20, 1),
            'cinematic', 'coming_soon' => '\fad(600,0)\fsp'.round($this->s * 0.008).'\t(0,800,\fsp0)',
            default => '\fad(350,0)\move('.$cx.','.($y + $rise).','.$cx.','.$y.',0,400)',
        };
    }

    /** Neon-style flicker on (alpha keyframes); $steady is the final alpha tag. */
    private function flicker(string $steady): string
    {
        $on = $steady !== '' ? $steady : '\alpha&H00&';
        $off = '\alpha&HFF&';

        return $off.'\t(0,1,'.$on.')\t(80,81,'.$off.')\t(150,151,'.$on.')\t(210,211,'.$off.')\t(330,331,'.$on.')\t(520,521,'.$off.')\t(560,561,'.$on.')';
    }

    /** Glitch: one horizontal slice of the text flashes first, then the whole text shows. */
    private function clipFlash(int $y, int $size, int $variant): string
    {
        $top = $y - $size;
        $slice = max(2, (int) round($size * 0.35));
        $offset = ($variant % 3) * $slice;

        return '\clip(0,'.($top + $offset).','.$this->w.','.($top + $offset + $slice).')\t(120,121,\clip(0,0,'.$this->w.','.$this->h.'))';
    }

    private function progress(): string
    {
        $cx = intdiv($this->w, 2);
        $y = $this->at['progress']['y'];
        $width = (int) round(min($this->w * 0.5, $this->s * 0.62));
        $height = max(4, (int) round($this->s * 0.012));
        $start = $this->time('progress');
        $end = $this->seconds() + 1;
        $fill = (int) round(($this->seconds() - $start - 0.3) * 1000);
        $left = $cx - intdiv($width, 2);
        $play = (int) round($this->s * 0.05);

        return $this->event(5, $start, $end, '\an4\pos('.$left.','.$y.')\1c&HFFFFFF&\1a&HB0&\bord0\shad0\fad(250,0)\p1', $this->rounded($width, $height, intdiv($height, 2)))
            .$this->event(6, $start, $end, '\an4\pos('.$left.','.$y.')\1c'.$this->bgr($this->design['accent']).'\bord0\shad0\fscx0\t(150,'.$fill.',\fscx100)\p1', $this->rounded($width, $height, intdiv($height, 2)))
            .$this->event(6, $start, $end, '\an5\pos('.($left - $play).','.$y.')\1c'.$this->bgr($this->design['accent']).'\bord0\shad0\fscx0\fscy0\t(0,250,\fscx115\fscy115)\t(250,400,\fscx100\fscy100)\t(900,1200,\fscx112\fscy112)\t(1200,1500,\fscx100\fscy100)\p1', $this->circle(intdiv($play, 2)))
            .$this->event(7, $start, $end, '\an5\pos('.($left - $play + (int) round($play * 0.05)).','.$y.')\1c&H111111&\bord0\shad0\fscx0\fscy0\t(0,250,\fscx115\fscy115)\t(250,400,\fscx100\fscy100)\p1', $this->icon('play', (int) round($play * 0.42)));
    }

    private function buttons(): string
    {
        $cy = $this->at['buttons']['y'];
        $height = $this->at['buttons']['h'];
        $font = (int) round($height * 0.44);
        $icon = (int) round($height * 0.42);
        $pad = (int) round($height * 0.42);
        $gap = (int) round($height * 0.14);
        $outline = in_array($this->template(), ['neon', 'elegant'], true);
        $buttons = $this->design['buttons'];
        $labels = array_map(fn (string $button): string => OutroTemplates::label($button, $this->locale, $this->labels), $buttons);
        $widths = array_map(fn (string $label): int => $pad + $icon + $gap + $this->measure($label, $font) + $pad, $labels);
        $space = (int) round($this->s * $this->unit * 0.03);
        $left = intdiv($this->w - array_sum($widths) - $space * (count($widths) - 1), 2);
        $start = $this->time('buttons');
        $tapAt = $this->tapTime();
        $end = $this->seconds() + 1;
        $script = '';
        $x = $left;
        foreach ($buttons as $i => $button) {
            $w = $widths[$i];
            $center = $x + intdiv($w, 2);
            $begin = $start + $i * 0.18;
            $tap = (int) round(($tapAt + ($this->template() === 'glitch' ? 0 : $i * 0.3) - $begin) * 1000);
            $in = match ($this->template()) {
                'neon', 'elegant', 'cinematic' => '\fad(400,0)',
                default => '\fscx0\fscy0\t(0,240,\fscx112\fscy112)\t(240,380,\fscx100\fscy100)',
            };
            $pressed = $this->template() !== 'glitch' || $i === count($buttons) - 1;
            $pulse = $pressed ? '\t('.$tap.','.($tap + 90).',\fscx90\fscy90)\t('.($tap + 90).','.($tap + 240).',\fscx104\fscy104)\t('.($tap + 240).','.($tap + 340).',\fscx100\fscy100)' : '';
            $filled = ! $outline && $i === count($buttons) - 1;
            $fill = $outline
                ? '\1a&HFF&\bord'.max(2, (int) round($height * 0.05)).'\3c'.$this->bgr($i === 0 ? '#FFFFFF' : $this->design['accent']).($this->template() === 'neon' ? '\blur2' : '')
                : '\1c'.$this->bgr($filled ? $this->design['accent'] : '#FFFFFF').'\bord0';
            $ink = $outline ? $this->design['text'] : '#141414';
            $script .= $this->event(8, $begin, $end, '\an5\pos('.$center.','.$cy.')'.$fill.'\shad0'.$in.$pulse.'\p1', $this->rounded($w, $height, intdiv($height, 2)));
            $iconX = $x + $pad + intdiv($icon, 2);
            $iconTags = '\an5\pos('.$iconX.','.$cy.')\1c'.$this->bgr($ink).'\bord0\shad0'.$in.$pulse;
            if ($button === 'like') {
                // The heart fills red when it is tapped, with a ripple.
                $script .= $this->event(9, $begin, $end, $iconTags.'\t('.$tap.','.($tap + 150).',\1c'.$this->bgr(self::RED).')\p1', $this->icon('like', $icon));
                $ripple = (int) round($height * 0.6);
                $script .= $this->event(7, $begin + $tap / 1000, $begin + $tap / 1000 + 0.65, '\an5\pos('.$iconX.','.$cy.')\1a&HFF&\bord'.max(2, (int) round($height * 0.04)).'\3c'.$this->bgr(self::RED).'\shad0\t(0,650,\fscx260\fscy260\3a&HFF&)\p1', $this->circle($ripple));
            } else {
                $script .= $this->event(9, $begin, $end, $iconTags.'\p1', $this->icon($button, $icon));
            }
            $textX = $iconX + intdiv($icon, 2) + $gap + intdiv($this->measure($labels[$i], $font), 2);
            $script .= $this->event(9, $begin, $end, '\an5\pos('.$textX.','.$cy.')\fs'.$font.'\b1\bord0\shad0\1c'.$this->bgr($ink).$in.$pulse, self::text($labels[$i]));
            if ($this->template() === 'glitch' && $i === count($buttons) - 1) {
                // A cursor glides in and taps the last button.
                $size = (int) round($height * 0.7);
                $script .= $this->event(10, $tapAt - 0.55, $end, '\an7\move('.($this->w - $size).','.($this->h - $size).','.($x + $w - intdiv($height, 2)).','.($cy - intdiv($size, 6)).',0,500)\1c&HFFFFFF&\bord'.max(2, (int) round($size * 0.06)).'\3c&H111111&\shad0\fad(150,0)\t(550,640,\fscx85\fscy85)\t(640,760,\fscx100\fscy100)\p1', $this->icon('cursor', $size));
            }
            $x += $w + $space;
        }

        return $script;
    }

    // ---- drawing helpers ----------------------------------------------------------------

    /** @return array{0: int, 1: int} */
    private function fit(array $size, int $box, int $maxWidth): array
    {
        [$lw, $lh] = $size;
        $scale = min($box / max(1, $lh), $maxWidth / max(1, $lw));

        return [max(2, (int) (round($lw * $scale / 2) * 2)), max(2, (int) (round($lh * $scale / 2) * 2))];
    }

    /** Width of text in pixels at the given ASS font size (font metrics when available). */
    private function measure(string $text, int $size): int
    {
        if ($this->font && is_file($this->font) && function_exists('imagettfbbox')) {
            $box = @imagettfbbox(max(1, $size) * 0.75, 0, $this->font, $text);
            if (is_array($box)) {
                return (int) ceil(abs($box[2] - $box[0]) * 1.1);
            }
        }

        return (int) ceil(mb_strlen($text) * $size * 0.62);
    }

    private function header(): string
    {
        $margin = (int) round($this->w * 0.07);

        return "[Script Info]\nScriptType: v4.00+\nPlayResX: {$this->w}\nPlayResY: {$this->h}\nWrapStyle: 0\nScaledBorderAndShadow: yes\n\n[V4+ Styles]\n"
            ."Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\n"
            .'Style: Card,Padauk,'.round($this->s * 0.05).',&H00FFFFFF,&H000000FF,&H00101010,&H90000000,0,0,0,0,100,100,0,0,1,0,'.max(1, (int) round($this->s * 0.003)).",5,{$margin},{$margin},0,1\n\n"
            ."[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n";
    }

    private function event(int $layer, float $start, float $end, string $tags, string $text): string
    {
        return 'Dialogue: '.$layer.','.self::assTime(max(0, $start)).','.self::assTime($end).',Card,,0,0,0,,{'.$tags.'}'.$text."\n";
    }

    private function rect(int $w, int $h): string
    {
        return "m 0 0 l $w 0 l $w $h l 0 $h";
    }

    private function rounded(int $w, int $h, int $r): string
    {
        $r = max(0, min($r, intdiv($w, 2), intdiv($h, 2)));
        $k = round($r * 0.4477, 1);

        return "m $r 0 l ".($w - $r).' 0 b '.($w - $k)." 0 $w $k $w $r l $w ".($h - $r)." b $w ".($h - $k).' '.($w - $k)." $h ".($w - $r)." $h l $r $h b $k $h 0 ".($h - $k).' 0 '.($h - $r)." l 0 $r b 0 $k $k 0 $r 0";
    }

    /** Circle of radius $r with its bounding box at ($x, $y). */
    private function circle(int $r, int $x = 0, int $y = 0): string
    {
        $k = round($r * 0.5523, 1);
        $cx = $x + $r;
        $cy = $y + $r;

        return "m $cx $y b ".($cx + $k)." $y ".($cx + $r).' '.($cy - $k).' '.($cx + $r)." $cy b ".($cx + $r).' '.($cy + $k).' '.($cx + $k).' '.($cy + $r)." $cx ".($cy + $r)
            .' b '.($cx - $k).' '.($cy + $r).' '.$x.' '.($cy + $k)." $x $cy b $x ".($cy - $k).' '.($cx - $k)." $y $cx $y";
    }

    /** Icons drawn on a 100-unit grid and scaled to $size pixels. */
    private function icon(string $name, int $size): string
    {
        $path = match ($name) {
            'like' => 'm 50 92 b 15 66 0 46 0 28 b 0 12 12 0 27 0 b 38 0 46 7 50 15 b 54 7 62 0 73 0 b 88 0 100 12 100 28 b 100 46 85 66 50 92',
            'subscribe' => 'm 50 4 b 30 4 20 20 20 40 l 20 62 l 8 78 l 92 78 l 80 62 l 80 40 b 80 20 70 4 50 4 m 38 84 b 38 98 62 98 62 84',
            'share' => 'm 50 2 l 78 32 l 58 32 l 58 62 l 42 62 l 42 32 l 22 32 m 10 50 l 26 50 l 26 84 l 74 84 l 74 50 l 90 50 l 90 98 l 10 98',
            'play' => 'm 20 8 l 92 50 l 20 92',
            'cursor' => 'm 0 0 l 0 78 l 20 60 l 34 92 l 48 86 l 34 54 l 62 54',
            default => 'm 38 0 l 62 0 l 62 38 l 100 38 l 100 62 l 62 62 l 62 100 l 38 100 l 38 62 l 0 62 l 0 38 l 38 38',
        };

        return (string) preg_replace_callback('/\d+(\.\d+)?/', fn (array $m): string => (string) round((float) $m[0] * $size / 100, 1), $path);
    }

    private function bgr(string $hex): string
    {
        $hex = ltrim($hex, '#');

        return '&H'.strtoupper(substr($hex, 4, 2).substr($hex, 2, 2).substr($hex, 0, 2)).'&';
    }

    private static function text(string $text, bool $trim = true): string
    {
        $text = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text);

        return str_replace(['\\', '{', '}'], ['＼', '｛', '｝'], $trim ? trim($text) : $text);
    }

    private static function assTime(float $seconds): string
    {
        $ticks = (int) round($seconds * 100);

        return sprintf('%d:%02d:%02d.%02d', intdiv($ticks, 360000), intdiv($ticks, 6000) % 60, intdiv($ticks, 100) % 60, $ticks % 100);
    }
}
