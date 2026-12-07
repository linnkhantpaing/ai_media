<?php

namespace App\Services\Media;

/**
 * Collects how long the current worker spends on AI requests and on pacing waits, per operation,
 * until the pipeline drains it into the run's timing record. Measurement only: nothing here changes
 * how a video is made.
 */
final class RunMeter
{
    /** @var array<string, array{seconds: float, count: int}> */
    private static array $data = [];

    public static function add(string $key, float $seconds, int $count = 1): void
    {
        $entry = self::$data[$key] ?? ['seconds' => 0.0, 'count' => 0];
        self::$data[$key] = ['seconds' => $entry['seconds'] + max(0.0, $seconds), 'count' => $entry['count'] + $count];
    }

    /** @return array<string, array{seconds: float, count: int}> */
    public static function drain(): array
    {
        $data = self::$data;
        self::$data = [];

        return $data;
    }
}
