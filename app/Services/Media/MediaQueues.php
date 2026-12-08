<?php

namespace App\Services\Media;

use App\Models\MediaRun;
use App\Support\MediaSettings;

/**
 * Which queue a media job goes to.
 *
 * "single" layout (default): every video job uses the one "media" queue, exactly as before.
 * "split" layout (MEDIA_QUEUE_LAYOUT=split): work that mostly waits on Gemini (analysis, voices,
 * previews) goes to "media-ai", where many light workers serve every customer at once; work that
 * needs the CPU (separation, scene clips, render) goes to "media-cpu-short" or "media-cpu-long",
 * read by the CPU workers short videos first. Scaling up later only changes worker counts.
 */
class MediaQueues
{
    public const INSPECT = 'media-inspect';

    public const LEGACY = 'media';

    public const AI = 'media-ai';

    public const CPU_SHORT = 'media-cpu-short';

    public const CPU_LONG = 'media-cpu-long';

    /** Every queue the media workers may be given. */
    public const ALL = [self::INSPECT, self::LEGACY, self::AI, self::CPU_SHORT, self::CPU_LONG];

    /** Queues that make videos (everything except the light inspect queue). */
    public const PROCESSING = [self::LEGACY, self::AI, self::CPU_SHORT, self::CPU_LONG];

    public const CPU = [self::CPU_SHORT, self::CPU_LONG];

    public static function split(): bool
    {
        return config('media.queue_layout') === 'split';
    }

    /** Queue for Gemini-bound work (and small jobs such as previews and cleanup). */
    public static function ai(): string
    {
        return self::split() ? self::AI : self::LEGACY;
    }

    /** Queue for CPU-bound work: videos up to the short limit go first. */
    public static function cpu(float $seconds): string
    {
        if (! self::split()) {
            return self::LEGACY;
        }

        return $seconds <= (float) config('media.cpu_short_seconds') ? self::CPU_SHORT : self::CPU_LONG;
    }

    /** "ai" or "cpu" for a run in the split layout; null in the single layout (one job does everything). */
    public static function lane(?MediaRun $run): ?string
    {
        if (! self::split()) {
            return null;
        }
        if (! $run || $run->phase !== 'generate') {
            return 'ai';
        }
        $settings = MediaSettings::normalize($run->settings ?? []);
        if (($settings['workflow'] ?? '') === 'shorts') {
            return 'cpu';
        }
        if ($settings['output'] === 'srt') {
            return 'ai';
        }

        return self::needsVoices($run) && ! self::voicesReady($run) ? 'ai' : 'cpu';
    }

    public static function queue(?string $lane, ?MediaRun $run): string
    {
        return match ($lane) {
            'ai' => self::AI,
            'cpu' => self::cpu((float) ($run?->project?->metadata['duration'] ?? 0)),
            default => self::LEGACY,
        };
    }

    /** Split layout: the export needs the CPU worker (everything except a subtitle-file-only export). */
    public static function rendersOnCpu(MediaRun $run): bool
    {
        return self::split() && $run->phase === 'generate' && MediaSettings::normalize($run->settings ?? [])['output'] !== 'srt';
    }

    /** Dubbed audio or video output: the narration is voiced before the scenes are cut. */
    public static function needsVoices(MediaRun $run): bool
    {
        $settings = MediaSettings::normalize($run->settings ?? []);

        return $settings['mode'] === 'dub' && $settings['output'] !== 'srt' && ($settings['workflow'] ?? '') !== 'shorts';
    }

    /** The voices were prepared for exactly this script, these settings and this speech model. */
    public static function voicesReady(MediaRun $run): bool
    {
        $ready = $run->artifacts['voices_ready'] ?? null;

        return is_string($ready) && hash_equals(self::voiceSignature($run), $ready);
    }

    public static function voiceSignature(MediaRun $run): string
    {
        return hash('sha256', json_encode([$run->lines ?? [], $run->settings ?? [], $run->artifacts['speech_model'] ?? null], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }
}
