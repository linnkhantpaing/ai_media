<?php

namespace App\Services\Media;

/**
 * Voice Lock: one fixed direction sent with every scene of a project, so separate TTS calls sound
 * like one narrator in one session, plus the "polish" mastering chain applied to every take.
 */
final class VoiceDirection
{
    /**
     * Voice engines: 1 = classic, 2 = Voice Lock with style presets, 3 = ZATLAN Voice (two tuned
     * narrators, spoken-text preparation, pace lock and one light master). Saved projects keep the
     * engine they were made with, so their cached takes and sound never change.
     */
    public const ENGINE = 3;

    public const LOCK = 2;

    /** Style presets shown in Studio, then the older deliveries that saved projects may still use. */
    public const DELIVERIES = [
        'recap' => 'Recap Classic: a confident, engaging movie-recap narrator. Clear and warm, a steady medium-fast pace, light emphasis on twists and key moments, never shouting.',
        'suspense' => 'Suspense: a low, controlled, slightly hushed voice that builds tension with deliberate pacing and short pauses before reveals, without whispering.',
        'storyteller' => 'Storyteller: a warm, expressive storyteller who draws the listener in, with natural rises and falls, as if telling a story to a friend.',
        'documentary' => 'Documentary: a calm, authoritative, neutral documentary narrator with even pacing and precise diction.',
        'energetic' => 'Energetic: a lively, upbeat narrator with bright energy and a quicker pace, still clear and never rushed or shouted.',
        'natural' => 'Natural: a clear, natural narrator with a relaxed, even delivery.',
        'calm' => 'Calm: a soft, calm and soothing narrator with an unhurried pace.',
        'dramatic' => 'Dramatic: a dramatic, cinematic narrator with strong but controlled emotion.',
        'serious' => 'Serious: a serious, grounded narrator with a firm, measured tone.',
        'warm' => 'Warm: a friendly, warm narrator with a gentle smile in the voice.',
        'custom' => '',
    ];

    public const POLISH = ['natural', 'broadcast', 'warm'];

    /** Loudness every take is levelled to (LUFS) before the mix, so no scene is louder or quieter. */
    public const TARGET_LUFS = -16.0;

    public static function engine(array $settings): int
    {
        $engine = (int) ($settings['voice_engine'] ?? 1);

        return $engine >= self::ENGINE ? self::ENGINE : ($engine >= self::LOCK ? self::LOCK : 1);
    }

    /** The narration direction sent with every scene (Voice Lock); identical text for all scenes. */
    public static function style(array $settings): string
    {
        if (self::engine($settings) === self::ENGINE) {
            return self::narrator($settings);
        }
        if (self::engine($settings) < self::LOCK) {
            return trim(($settings['voice_style'] ?? '').' Delivery: '.($settings['voice_delivery'] ?? 'natural').'. Pronunciation: '.json_encode($settings['name_dictionary'] ?? [], JSON_UNESCAPED_UNICODE));
        }
        $delivery = self::DELIVERIES[$settings['voice_delivery'] ?? 'recap'] ?? self::DELIVERIES['recap'];
        $parts = [
            'Voice lock: you are the one and only narrator of a single continuous movie recap. Keep exactly the same voice character, pitch range, loudness, energy and pace in every part.',
            'This text is one part in the middle of that narration: continue naturally, do not read it like an introduction or an ending, add no greeting or sign-off, and do not add, skip or repeat words.',
            'Pause only where the punctuation asks for it, with short natural breaths.',
            $delivery,
        ];
        if (trim((string) ($settings['voice_style'] ?? '')) !== '') {
            $parts[] = 'Creator instructions: '.trim((string) $settings['voice_style']);
        }
        if (! empty($settings['name_dictionary'])) {
            $parts[] = 'Pronunciation: '.json_encode($settings['name_dictionary'], JSON_UNESCAPED_UNICODE);
        }

        return implode(' ', $parts);
    }

    /** Asks the narrator for a real faster take (a person talking quicker keeps the same voice). */
    public static function faster(float $hint): string
    {
        if ($hint <= 1.0) {
            return '';
        }
        $percent = (int) round(($hint - 1) * 100);

        return ' For this part only, speak about '.$percent.'% faster than your usual pace, the way a person talks a little quicker when time is short: exactly the same voice and tone, every word clear.';
    }

    /**
     * ZATLAN Voice direction: identical for every scene of a project, short and concrete, with no
     * style presets, so separate takes sound like one narrator in one session.
     */
    private static function narrator(array $settings): string
    {
        $parts = [
            'You are the one narrator of a whole video. Read the text exactly as written: do not add, skip or repeat words, and add no greeting or sign-off.',
            'Speak like a skilled storyteller telling a friend about a film: warm, clear and natural, with natural rises and falls and gentle emphasis on key moments. Never theatrical, rushed, sing-song or robotic.',
            'Keep exactly the same voice, energy, loudness and a steady, even pace in every part. This text continues the narration from the previous part, so do not read it like an opening or an ending.',
            'Pause briefly at commas (၊ or ,) and a little longer at full stops (။ or .), with short natural breaths.',
        ];
        if (trim((string) ($settings['voice_style'] ?? '')) !== '') {
            $parts[] = 'Pronunciation notes from the creator: '.trim((string) $settings['voice_style']);
        }
        if (! empty($settings['name_dictionary'])) {
            $parts[] = 'Pronounce these names as given: '.json_encode($settings['name_dictionary'], JSON_UNESCAPED_UNICODE);
        }

        return implode(' ', $parts);
    }

    /**
     * Tone shaping before the level match. Natural only levels the take; Broadcast adds a clean
     * low cut, presence and gentle compression (the "radio voice"); Warm adds body and softer highs.
     */
    public static function polishChain(string $polish, bool $deesser): string
    {
        $deess = $deesser ? ',deesser=i=0.4:m=0.5:f=0.5' : '';

        return match ($polish) {
            // ZATLAN Voice: keep the narrator's own sound; only remove rumble and even out peaks.
            'clean' => 'highpass=f=70'.$deess.',acompressor=threshold=-24dB:ratio=2:attack=12:release=160:makeup=1',
            'broadcast' => 'highpass=f=75,equalizer=f=250:t=q:w=1.2:g=-2,equalizer=f=3200:t=q:w=1:g=2.5,highshelf=f=8000:g=1.5'.$deess.',acompressor=threshold=-20dB:ratio=3:attack=6:release=90:makeup=2',
            'warm' => 'highpass=f=60,equalizer=f=180:t=q:w=1:g=2,equalizer=f=3000:t=q:w=1:g=0.5,highshelf=f=7500:g=-1.5'.$deess.',acompressor=threshold=-22dB:ratio=2.5:attack=10:release=120:makeup=1.5',
            default => 'highpass=f=50',
        };
    }
}
