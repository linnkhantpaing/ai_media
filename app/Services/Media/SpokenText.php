<?php

namespace App\Services\Media;

/**
 * Turns script text into what a narrator should actually say, and counts spoken syllables so every
 * take can be checked and locked to one pace. Only the text sent to speech changes; subtitles keep
 * the script as written.
 */
final class SpokenText
{
    private const DIGITS = ['သုည', 'တစ်', 'နှစ်', 'သုံး', 'လေး', 'ငါး', 'ခြောက်', 'ခုနစ်', 'ရှစ်', 'ကိုး'];

    /** Place names for 10^0 … 10^6, and the creaky-tone form used when smaller places follow. */
    private const PLACES = ['', 'ဆယ်', 'ရာ', 'ထောင်', 'သောင်း', 'သိန်း', 'သန်း'];

    private const LINKED = [1 => 'ဆယ့်', 2 => 'ရာ့', 3 => 'ထောင့်'];

    /**
     * A Myanmar syllable starts at a consonant or independent vowel that is not closed by asat or a
     * virama (those end the previous syllable); a stacked consonant starts a new one (ကမ္ဘာ = 2).
     */
    private const SYLLABLE = '/[\x{1000}-\x{102A}\x{103F}\x{104C}-\x{104F}](?!\x{1037}?[\x{103A}\x{1039}])/u';

    public static function prepare(string $text, string $language): string
    {
        $text = preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}\x{200D}]/u', '', $text) ?? $text;
        $text = str_replace(['…', '...'], $language === 'my' ? '၊ ' : ', ', $text);
        $text = preg_replace('/[#*_~^|<>\[\]{}"“”«»`]/u', ' ', $text) ?? $text;
        if ($language === 'my') {
            $text = self::burmeseNumbers($text);
        }
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        $text = preg_replace('/\s+([၊။,.!?])/u', '$1', $text) ?? $text;
        if ($language === 'my' && $text !== '' && ! preg_match('/[။!?]$/u', $text)) {
            $text .= '။';
        }

        return $text;
    }

    /** Spoken units: Myanmar syllables, Latin vowel groups and Thai letters, for pace measurement. */
    public static function syllables(string $text): int
    {
        $count = preg_match_all(self::SYLLABLE, $text);
        $count += preg_match_all('/[aeiouy]+/iu', $text);
        $count += (int) round(preg_match_all('/[\x{0E01}-\x{0E2E}]/u', $text) * 0.8);

        return (int) $count;
    }

    /** Burmese reading of a whole number, e.g. 2024 → နှစ်ထောင့်နှစ်ဆယ့်လေး. */
    public static function burmeseNumber(int $number): string
    {
        if ($number === 0) {
            return self::DIGITS[0];
        }
        if ($number >= 10_000_000) {
            $millions = intdiv($number, 1_000_000);
            $rest = $number % 1_000_000;

            return self::burmeseNumber($millions).'သန်း'.($rest > 0 ? self::burmeseNumber($rest) : '');
        }
        $words = '';
        for ($place = 6; $place >= 0; $place--) {
            $unit = 10 ** $place;
            $digit = intdiv($number, $unit) % 10;
            if ($digit === 0) {
                continue;
            }
            $lower = $number % $unit;
            $words .= self::DIGITS[$digit].($lower > 0 && isset(self::LINKED[$place]) ? self::LINKED[$place] : self::PLACES[$place]);
        }

        return $words;
    }

    private static function burmeseNumbers(string $text): string
    {
        $text = strtr($text, ['၀' => '0', '၁' => '1', '၂' => '2', '၃' => '3', '၄' => '4', '၅' => '5', '၆' => '6', '၇' => '7', '၈' => '8', '၉' => '9']);
        $text = preg_replace('/(?<=\d),(?=\d{3}\b)/u', '', $text) ?? $text;
        $text = preg_replace_callback('/(\d{1,12})(?:\.(\d+))?(?:\s*(%))?/u', function (array $match): string {
            $words = self::burmeseNumber((int) $match[1]);
            if (($match[2] ?? '') !== '') {
                $words .= 'ဒသမ'.implode('', array_map(fn (string $digit): string => self::DIGITS[(int) $digit], str_split($match[2])));
            }

            return ($match[3] ?? '') === '%' ? $words.'ရာခိုင်နှုန်း' : $words;
        }, $text) ?? $text;

        return $text;
    }
}
