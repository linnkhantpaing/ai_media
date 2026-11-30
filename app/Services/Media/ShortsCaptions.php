<?php

namespace App\Services\Media;

/**
 * Animated captions for Shorts as an ASS script (rendered by ffmpeg/libass).
 *
 * Every caption "beat" (1–4 words) is one line; inside it each word is timed by its share of
 * the beat and animated with ASS override tags, so the spoken word pops, fills, bounces, glows
 * or gets a marker. The clip title sits in a box at the top for the whole clip, and a thin
 * progress bar runs along the top edge. Text is never executed: braces and backslashes are
 * replaced before they reach the script.
 */
class ShortsCaptions
{
    /** Latin display font per style; Burmese captions always use Padauk Bold. */
    private const FONTS = ['pop' => 'Poppins ExtraBold', 'karaoke' => 'Poppins Bold', 'bounce' => 'Anton', 'neon' => 'Bebas Neue',
        'marker' => 'Poppins ExtraBold', 'typewriter' => 'Poppins Bold', 'comic' => 'Bangers', 'minimal' => 'Poppins Bold'];

    /** Base caption size at 1080 px width. */
    private const SIZES = ['pop' => 112, 'karaoke' => 100, 'bounce' => 124, 'neon' => 140, 'marker' => 100, 'typewriter' => 82, 'comic' => 128, 'minimal' => 82];

    public function script(array $clip, array $settings, int $width, int $height): string
    {
        $style = in_array($settings['caption_style'] ?? 'pop', array_keys(self::FONTS), true) ? $settings['caption_style'] : 'pop';
        $k = $width / 1080;
        $accent = $this->color($settings['caption_color'] ?? '#FFD400');
        $sample = implode(' ', array_column($clip['beats'] ?? [], 'text')).' '.($clip['title'] ?? '');
        $burmese = (bool) preg_match('/[\x{1000}-\x{109F}]/u', $sample);
        $font = $burmese ? 'Padauk' : self::FONTS[$style];
        $size = (int) round(self::SIZES[$style] * $k * (float) ($settings['caption_size'] ?? 1) * ($burmese ? 0.82 : 1));
        $outline = (int) round(['pop' => 7, 'karaoke' => 6, 'bounce' => 6, 'neon' => 2, 'marker' => 6, 'typewriter' => 16, 'comic' => 8, 'minimal' => 3][$style] * $k);
        $shadow = (int) round(['pop' => 4, 'karaoke' => 3, 'bounce' => 5, 'neon' => 0, 'marker' => 3, 'typewriter' => 0, 'comic' => 5, 'minimal' => 2][$style] * $k);
        $primary = $style === 'comic' ? $accent : '&H00FFFFFF&';
        $secondary = '&H00FFFFFF&';
        $fill = $style === 'karaoke' ? $accent : $primary;
        $border = $style === 'typewriter' ? 3 : 1;
        $back = $style === 'typewriter' ? '&H59000000&' : '&H99000000&';
        $outlineColor = $style === 'neon' ? $accent : ($style === 'typewriter' ? '&H4D000000&' : '&H00000000&');
        $titleFont = $burmese ? 'Padauk' : ($style === 'comic' ? 'Bangers' : ($style === 'neon' ? 'Bebas Neue' : 'Poppins ExtraBold'));
        $titleSize = (int) round(($style === 'neon' ? 104 : ($style === 'comic' ? 96 : 70)) * $k * ($burmese ? 0.85 : 1));
        [$titleFill, $titleBack] = match ($style) {
            'pop', 'comic', 'marker' => ['&H00101010&', $accent], 'neon' => [$accent, '&H00000000&'], default => ['&H00FFFFFF&', '&H40000000&'],
        };
        $margin = (int) round(70 * $k);
        $ass = "[Script Info]\nScriptType: v4.00+\nPlayResX: {$width}\nPlayResY: {$height}\nWrapStyle: 0\nScaledBorderAndShadow: yes\n\n[V4+ Styles]\n"
            ."Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding\n"
            ."Style: Cap,{$font},{$size},{$fill},{$secondary},{$outlineColor},{$back},-1,0,0,0,100,100,".($style === 'neon' && ! $burmese ? 3 : 0).",0,{$border},{$outline},{$shadow},5,{$margin},{$margin},0,1\n"
            ."Style: Title,{$titleFont},{$titleSize},{$titleFill},&H00FFFFFF&,{$titleBack},&H80000000&,-1,0,0,0,100,100,0,0,".($style === 'neon' ? 1 : 3).','.(int) round(($style === 'neon' ? 3 : 18) * $k).",0,8,{$margin},{$margin},0,1\n"
            ."Style: Bar,Poppins Bold,10,{$accent},&H00FFFFFF&,&H00000000&,&H00000000&,0,0,0,0,100,100,0,0,1,0,0,7,0,0,0,1\n\n"
            ."[Events]\nFormat: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text\n";
        $length = max(0.5, (float) $clip['end'] - (float) $clip['start']);
        $x = (int) round($width / 2);
        $y = (int) round($height * ['upper' => 0.34, 'middle' => 0.64, 'lower' => 0.78][$settings['caption_position'] ?? 'middle']);
        $barHeight = max(4, (int) round(8 * $k));
        $ass .= 'Dialogue: 0,'.$this->time(0).','.$this->time($length).',Bar,,0,0,0,,{\an7\pos(0,0)\p1\fscx0\t(0,'.(int) round($length * 1000).',\fscx100)}m 0 0 l '.$width.' 0 '.$width.' '.$barHeight.' 0 '.$barHeight."{\\p0}\n";
        if (($settings['caption_title'] ?? true) && trim((string) ($clip['title'] ?? '')) !== '') {
            $title = $this->text($this->case((string) $clip['title'], $settings, $style));
            $glow = $style === 'neon' ? '\blur6' : '';
            $ass .= 'Dialogue: 2,'.$this->time(0).','.$this->time($length).',Title,,0,0,0,,{\an8\pos('.$x.','.(int) round($height * 0.11).')\fad(220,0)\fscx82\fscy82\t(0,220,\fscx100\fscy100)'.$glow.'}'.$title."\n";
        }
        if (! ($settings['caption_words'] ?? true)) {
            return $ass;
        }
        foreach (array_values($clip['beats'] ?? []) as $index => $beat) {
            $from = max(0, (float) $beat['start'] - (float) $clip['start']);
            $to = min($length, (float) $beat['end'] - (float) $clip['start']);
            if ($to - $from < 0.08) {
                continue;
            }
            $words = preg_split('/\s+/u', trim($this->case((string) $beat['text'], $settings, $style)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if ($words === []) {
                continue;
            }
            $highlight = mb_strtolower($this->case((string) ($beat['highlight'] ?? ''), $settings, $style));
            $spans = $this->timings($words, ($to - $from) * 1000);
            $ass .= $this->line($style, $words, $spans, $highlight, $from, $to, $index, $accent, $x, $y, $k);
        }

        return $ass;
    }

    /** One beat as one or two dialogue lines with per-word animation. */
    private function line(string $style, array $words, array $spans, string $highlight, float $from, float $to, int $index, string $accent, int $x, int $y, float $k): string
    {
        $white = '&H00FFFFFF&';
        $dark = '&H00101010&';
        $red = '&H003D3DFF&';
        $pos = '\an5\pos('.$x.','.$y.')';
        $parts = [];
        foreach ($words as $i => $word) {
            [$a, $b] = $spans[$i];
            $key = $highlight !== '' && mb_strtolower(trim($word, '.,!?…:;"\'')) === trim($highlight, '.,!?…:;"\'');
            $text = $this->text($word);
            $parts[] = match ($style) {
                'pop' => '{\1c'.($key ? $accent : $white).'\t('.$a.','.($a + 70).',\1c'.($key ? $white : $accent).'\fscx112\fscy112)\t('.$b.','.($b + 90).',\1c'.($key ? $accent : $white).'\fscx100\fscy100)}'.$text,
                'karaoke' => '{\kf'.max(1, (int) round(($b - $a) / 10)).($key ? '\fscx108\fscy108' : '').'}'.$text,
                'bounce' => '{\alpha&HFF&\fscx40\fscy40'.($key ? '\1c'.$accent : '').'\t('.$a.','.($a + 1).',\alpha&H00&)\t('.$a.','.($a + 120).',\fscx120\fscy120)\t('.($a + 120).','.($a + 200).',\fscx100\fscy100)}'.$text,
                'neon' => '{\1c'.($key ? $accent : $white).'\t('.$a.','.($a + 60).',\1c'.$accent.'\3c'.$white.')\t('.$b.','.($b + 120).',\1c'.($key ? $accent : $white).'\3c'.$accent.')}'.$text,
                'marker' => '{\1c'.($key ? $accent : $white).'\t('.$a.','.($a + 50).',\3c'.$accent.'\bord'.(int) round(20 * $k).'\1c'.$dark.'\shad0)\t('.$b.','.($b + 70).',\3c&H00000000&\bord'.(int) round(6 * $k).'\1c'.($key ? $accent : $white).')}'.$text,
                'typewriter' => '{\alpha&HFF&'.($key ? '\1c'.$accent : '').'\t('.$a.','.($a + 1).',\alpha&H00&)}'.$text,
                'comic' => '{'.($key ? '\1c'.$red : '').'\t('.$a.','.($a + 60).',\1c'.$white.'\fscx110\fscy110)\t('.$b.','.($b + 80).',\1c'.($key ? $red : $accent).'\fscx100\fscy100)}'.$text,
                default => '{\1c'.($key ? $accent : $white).'}'.$text,
            };
        }
        $body = implode(' ', $parts);
        $entrance = match ($style) {
            'pop', 'marker' => '\fad(40,0)\fscx84\fscy84\t(0,110,\fscx100\fscy100)',
            'karaoke' => '\fad(60,40)',
            'neon' => '\fad(120,80)',
            'comic' => '\frz'.($index % 2 ? '3' : '-3').'\fscx60\fscy60\t(0,130,\fscx110\fscy110)\t(130,210,\fscx100\fscy100)',
            'minimal' => '\fad(150,120)',
            default => '',
        };
        $start = $this->time($from);
        $end = $this->time($to);
        $line = 'Dialogue: 1,'.$start.','.$end.',Cap,,0,0,0,,{'.$pos.$entrance.'}'.$body."\n";
        if ($style === 'neon') {
            // Soft coloured glow under the crisp text.
            $glow = preg_replace('/\{[^}]*\}/u', '', $body);
            $line = 'Dialogue: 0,'.$start.','.$end.',Cap,,0,0,0,,{'.$pos.$entrance.'\1c'.$accent.'\3c'.$accent.'\bord'.(int) round(8 * $k).'\blur'.(int) round(10 * $k).'\alpha&H70&}'.$glow."\n".$line;
        }

        return $line;
    }

    /** Word start/end in ms relative to the beat, weighted by word length. */
    private function timings(array $words, float $total): array
    {
        $weights = array_map(fn ($word) => mb_strlen($word) + 2, $words);
        $sum = array_sum($weights);
        $cursor = 0.0;
        $result = [];
        foreach ($weights as $weight) {
            $span = $total * $weight / $sum;
            $result[] = [(int) round($cursor), (int) round($cursor + $span)];
            $cursor += $span;
        }

        return $result;
    }

    private function case(string $text, array $settings, string $style): string
    {
        return ($settings['caption_case'] ?? 'upper') === 'upper' && $style !== 'minimal' ? mb_strtoupper($text) : $text;
    }

    /** Escapes text so it can never become ASS override tags. */
    private function text(string $text): string
    {
        return str_replace(['\\', '{', '}', "\n", "\r"], ['＼', '｛', '｝', ' ', ' '], $text);
    }

    private function color(string $hex): string
    {
        $hex = ltrim(strtoupper($hex), '#');
        if (! preg_match('/^[0-9A-F]{6}$/', $hex)) {
            $hex = 'FFD400';
        }

        return '&H00'.substr($hex, 4, 2).substr($hex, 2, 2).substr($hex, 0, 2).'&';
    }

    private function time(float $seconds): string
    {
        $ticks = (int) round($seconds * 100);

        return sprintf('%d:%02d:%02d.%02d', intdiv($ticks, 360000), intdiv($ticks, 6000) % 60, intdiv($ticks, 100) % 60, $ticks % 100);
    }
}
