<?php

namespace App\Services\Media;

/**
 * Places translated voices on the original video's timeline without changing the picture or the
 * narrator's sound. Each voice is spoken at its natural pace; when it is longer than the speech it
 * replaces it may use the quiet time around it (start up to LEAD s early, run on into the silence
 * before the next speech, and push the next voice up to PUSH s later). Only what still does not fit
 * is sped up, and a rate above MAX_RATE tells the caller to shorten that line's wording instead.
 */
final class DubTimeline
{
    /** Seconds a voice may start before its original speech when that moment is quiet. */
    public const LEAD = 0.3;

    /** Seconds the next voice may start after its original speech to make room. */
    public const PUSH = 0.6;

    /** Shortest silence kept between two voices. */
    public const BREATH = 0.12;

    /** Fastest a voice may be played without the change being heard; above it the line is shortened. */
    public const MAX_RATE = 1.04;

    /**
     * @param  list<array{start: float, end: float, voice: float}>  $items  sorted, non-overlapping speech with natural voice length
     * @return list<array{begin: float, length: float, speak: float, rate: float, room: float}>
     *                                                                                          begin/length: the video piece the voice opens; speak: how long the voice plays; rate: speed-up
     *                                                                                          needed (1 = natural); room: the most time this voice could have at natural pace
     */
    public static function plan(array $items, float $sourceEnd): array
    {
        $slots = [];
        $voiceEnd = 0.0;
        $count = count($items);
        foreach ($items as $i => $item) {
            $start = (float) $item['start'];
            $voice = max(0.0, (float) $item['voice']);
            $next = $i + 1 < $count ? (float) $items[$i + 1]['start'] : $sourceEnd;
            $latestEnd = min($sourceEnd, $i + 1 < $count ? $next + self::PUSH : $sourceEnd);
            $earliest = max(0.0, $start - self::LEAD, $i > 0 ? $voiceEnd + self::BREATH : 0.0);
            // Start with the original speech. A voice that would run into the next speech first starts a
            // little earlier (if quiet before); only what still does not fit pushes the next voice later.
            $begin = max($earliest, min($start, $next - $voice));
            $room = max(0.01, $latestEnd - $begin);
            $rate = $voice <= $room ? 1.0 : $voice / $room;
            $speak = $voice / $rate;
            $slots[] = ['begin' => round($begin, 3), 'speak' => round($speak, 3), 'rate' => round($rate, 4), 'room' => round($room, 3)];
            $voiceEnd = $begin + $speak;
        }
        foreach ($slots as $i => &$slot) {
            $until = $slots[$i + 1]['begin'] ?? max($sourceEnd, $slot['begin'] + $slot['speak']);
            $slot['length'] = round(max($slot['speak'], $until - $slot['begin']), 3);
        }
        unset($slot);

        return $slots;
    }
}
