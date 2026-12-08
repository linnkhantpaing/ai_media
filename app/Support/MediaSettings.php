<?php

namespace App\Support;

use App\Models\User;
use App\Services\Brand\BrandKits;
use App\Services\Brand\OutroTemplates;
use App\Services\Media\MediaBackground;
use App\Services\Media\ProjectDefaults;
use App\Services\Media\VoiceDirection;
use App\Services\StudioPreferences;

final class MediaSettings
{
    public const LANGUAGES = ['auto', 'zh', 'en', 'hi', 'ko', 'ja', 'th', 'es', 'id', 'vi', 'my'];

    public const DEFAULTS = [
        'mode' => 'subs', 'source_lang' => 'auto', 'output' => 'burn',
        'burn_subtitles' => true, 'audio_track' => 'mix', 'duck_background' => true,
        'review_before_render' => true, 'aspect' => 'original', 'fill' => 'auto',
        'voice' => 'Sulafat', 'voice_style' => '', 'speech_rate' => 1.0,
        'voice_volume' => 1.0, 'keep_background' => false, 'background_volume' => 0.35,
        'cover_mode' => 'off', 'cover_style' => 'smart_blur',
        'cover_top' => 0.78, 'cover_height' => 0.16,
        'subtitle_color' => '#FFFFFF', 'subtitle_lift' => 0.08, 'max_video_speed' => 1.35,
    ];

    public const STUDIO_DEFAULTS = [
        'workflow' => 'translate', 'narration_lang' => 'my', 'subtitle_lang' => 'same',
        'target_seconds' => 600, 'narration_style' => 'standard', 'story_order' => 'chronological',
        'spoilers' => 'include', 'custom_style' => '', 'character_focus' => '', 'instructions' => '',
        'name_dictionary' => [], 'voice_delivery' => 'natural', 'voice_pitch' => 0, 'voice_polish' => 'broadcast', 'voice_engine' => 1,
        'subtitle_font' => 'Padauk', 'subtitle_size' => 0, 'subtitle_bold' => false,
        'subtitle_outline' => 2, 'subtitle_shadow' => 1, 'subtitle_background' => false,
        'subtitle_position' => 'bottom', 'subtitle_opacity' => 0.5, 'quality' => 'source', 'fit_script_to_speed' => false,
        // Shorts Maker
        'shorts_count' => 1, 'shorts_length' => 'short', 'shorts_framing' => 'smart', 'caption_style' => 'pop', 'caption_lang' => 'original',
        'caption_title' => true, 'caption_words' => true, 'caption_position' => 'middle', 'caption_color' => '#FFD400', 'caption_size' => 1.0, 'caption_case' => 'upper', 'shorts_cover' => false,
        // Brand Kit mark, outro card and background music (MP4 exports; plan features brand_logo / music).
        'brand_mark' => 'off', 'brand_corner' => 'tr', 'brand_size' => 'm', 'brand_opacity' => 0.8, 'brand_outro' => false, 'brand_outro_design' => [],
        'music_track' => '', 'music_volume' => 0.25, 'music_duck' => true,
        // Keep background: "clean" separates the original voices out (default); "fast" keeps the
        // original sound and lowers it under the narration (only while config media.fast_background is on).
        'background_source' => 'clean',
    ];

    /** Keep background with the original sound ducked under the narration, without separation. */
    public static function fastBackground(array $settings): bool
    {
        return (bool) ($settings['keep_background'] ?? false) && ($settings['background_source'] ?? 'clean') === 'fast' && (bool) config('media.fast_background');
    }

    public const BRAND_MARKS = ['off', 'corner', 'center', 'moving'];

    public const BRAND_CORNERS = ['tl', 'tr', 'bl', 'br'];

    public const BRAND_SIZES = ['s', 'm', 'l'];

    public const CAPTION_STYLES = ['pop', 'karaoke', 'bounce', 'neon', 'marker', 'typewriter', 'comic', 'minimal'];

    /** Clip length ranges in seconds for each Shorts length choice. */
    public const SHORTS_LENGTHS = ['short' => [15, 30], 'medium' => [30, 60], 'long' => [60, 90]];

    public static function keys(): array
    {
        return array_keys([...self::DEFAULTS, ...self::STUDIO_DEFAULTS]);
    }

    public static function defaults(?int $userId = null): array
    {
        $settings = app(ProjectDefaults::class)->resolved();
        if ($userId !== null) {
            $user = User::findOrFail($userId);
            $settings = self::normalize(array_replace($settings, app(StudioPreferences::class)->overrides($user)));
            $settings['name_dictionary'] = $user->recap_name_dictionary ?? [];
            // New projects start with the customer's Brand Kit choices.
            $settings = [...$settings, ...app(BrandKits::class)->projectDefaults($user)];
        }
        // New projects use ZATLAN Voice; saved projects keep the engine and voice they were made with.
        $settings['voice_engine'] = VoiceDirection::ENGINE;
        $settings['voice'] = self::zatlanVoice((string) ($settings['voice'] ?? ''));
        $settings['speech_rate'] = 1.0;
        $settings['voice_pitch'] = 0.0;
        // Narration + the original background music is the default whenever the customer's plan
        // includes it and the separation engine is ready; otherwise narration only.
        if ($userId !== null) {
            $features = app(StudioPreferences::class)->features(User::findOrFail($userId));
            $settings['keep_background'] = ($features === null || ($features['keep_background'] ?? false)) && app(MediaBackground::class)->available();
            $settings['audio_track'] = 'mix';
        }

        return $settings;
    }

    public static function normalize(array $settings): array
    {
        $result = array_replace([...self::DEFAULTS, ...self::STUDIO_DEFAULTS], array_intersect_key($settings, [...self::DEFAULTS, ...self::STUDIO_DEFAULTS]));
        foreach (['review_before_render', 'keep_background', 'burn_subtitles', 'duck_background', 'subtitle_bold', 'subtitle_background', 'fit_script_to_speed', 'caption_title', 'caption_words', 'shorts_cover', 'brand_outro', 'music_duck'] as $key) {
            $result[$key] = filter_var($result[$key], FILTER_VALIDATE_BOOL);
        }
        foreach (['speech_rate', 'voice_volume', 'background_volume', 'cover_top', 'cover_height', 'subtitle_lift', 'max_video_speed', 'voice_pitch', 'subtitle_size', 'subtitle_outline', 'subtitle_shadow', 'subtitle_opacity', 'caption_size', 'brand_opacity', 'music_volume'] as $key) {
            $result[$key] = (float) $result[$key];
        }
        if (in_array($result['output'], ['mp3', 'wav'], true) && $result['audio_track'] === 'narration') {
            $result['keep_background'] = false;
        }
        $result['target_seconds'] = (int) $result['target_seconds'];
        $result['voice_engine'] = (int) $result['voice_engine'];
        if ($result['voice_engine'] >= VoiceDirection::ENGINE) {
            // ZATLAN Voice: one male and one female narrator at a locked pace, no pitch shift.
            $result['voice'] = self::zatlanVoice((string) $result['voice']);
            $result['speech_rate'] = 1.0;
            $result['voice_pitch'] = 0.0;
        }
        $result['shorts_count'] = max(1, min(5, (int) $result['shorts_count']));
        $result['caption_color'] = strtoupper((string) $result['caption_color']);
        foreach (['custom_style', 'character_focus', 'instructions'] as $key) {
            $result[$key] = (string) ($result[$key] ?? '');
        }
        $result['brand_mark'] = in_array($result['brand_mark'], self::BRAND_MARKS, true) ? $result['brand_mark'] : 'off';
        $result['brand_corner'] = in_array($result['brand_corner'], self::BRAND_CORNERS, true) ? $result['brand_corner'] : 'tr';
        $result['brand_size'] = in_array($result['brand_size'], self::BRAND_SIZES, true) ? $result['brand_size'] : 'm';
        $result['brand_opacity'] = max(0.1, min(1, $result['brand_opacity']));
        $result['music_volume'] = max(0, min(1, $result['music_volume']));
        $result['brand_outro_design'] = OutroTemplates::normalize($result['brand_outro_design']);
        $result['music_track'] = preg_match('/^[0-9]{1,10}$/', (string) $result['music_track']) ? (string) $result['music_track'] : '';
        $result['background_source'] = $result['background_source'] === 'fast' && config('media.fast_background') ? 'fast' : 'clean';
        $result['voice_style'] = (string) ($result['voice_style'] ?? '');
        $result['subtitle_color'] = strtoupper($result['subtitle_color']);

        return $result;
    }

    /** Maps an older narrator to the ZATLAN Voice of the same gender. */
    public static function zatlanVoice(string $voice): string
    {
        $voices = config('media.voices');
        if (in_array($voice, $voices, true)) {
            return $voice;
        }

        return config('media.legacy_voices')[$voice] ?? $voices[1] ?? $voices[0];
    }
}
