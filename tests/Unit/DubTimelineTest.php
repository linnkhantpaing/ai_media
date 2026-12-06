<?php

namespace Tests\Unit;

use App\Services\Media\DubTimeline;
use PHPUnit\Framework\TestCase;

class DubTimelineTest extends TestCase
{
    public function test_a_longer_voice_uses_the_quiet_time_after_its_speech_at_natural_pace(): void
    {
        // 5 s scene: original says it fast in 3 s, then 2 s of quiet before the next speech.
        $plan = DubTimeline::plan([['start' => 0, 'end' => 3, 'voice' => 4.6], ['start' => 5, 'end' => 7, 'voice' => 1.5]], 10);

        $this->assertSame(1.0, $plan[0]['rate'], 'No speed-up: same voice colour.');
        $this->assertSame(0.0, $plan[0]['begin']);
        $this->assertSame(4.6, $plan[0]['speak']);
        $this->assertSame(5.0, $plan[1]['begin'], 'The next voice still starts with its own speech.');
    }

    public function test_without_quiet_time_it_borrows_a_little_and_only_then_speeds_up_slightly(): void
    {
        // 3 s of speech, the next speech starts right after: borrow up to 0.6 s from the next line.
        $plan = DubTimeline::plan([['start' => 0, 'end' => 3, 'voice' => 3.5], ['start' => 3, 'end' => 6, 'voice' => 2.6]], 6);

        $this->assertSame(1.0, $plan[0]['rate']);
        $this->assertEqualsWithDelta(3.62, $plan[1]['begin'], 0.001, 'The next voice waits for the first one plus a breath.');
        $this->assertGreaterThan(DubTimeline::MAX_RATE, $plan[1]['rate'], 'A ~10% speed-up would be heard, so the caller shortens this line instead.');
        $this->assertSame(DubTimeline::MAX_RATE, 1.04);
    }

    public function test_a_voice_starts_up_to_three_tenths_early_when_that_moment_is_quiet(): void
    {
        $plan = DubTimeline::plan([['start' => 1, 'end' => 2, 'voice' => 2.0], ['start' => 2.5, 'end' => 4, 'voice' => 1.0]], 6);

        $this->assertSame(0.7, $plan[0]['begin']);
        $this->assertSame(1.0, $plan[0]['rate']);
    }

    public function test_a_voice_far_too_long_asks_for_a_shorter_line(): void
    {
        $plan = DubTimeline::plan([['start' => 1, 'end' => 3, 'voice' => 6.0], ['start' => 3.2, 'end' => 5, 'voice' => 2.0]], 8);

        $this->assertGreaterThan(DubTimeline::MAX_RATE, $plan[0]['rate'], 'The caller rewrites this line shorter.');
        $this->assertEqualsWithDelta(3.1, $plan[0]['room'], 0.001, 'Room is the most time available at natural pace.');
    }

    public function test_pieces_cover_the_video_exactly_and_voices_never_overlap(): void
    {
        $items = [['start' => 0.5, 'end' => 2, 'voice' => 2.8], ['start' => 2.4, 'end' => 3, 'voice' => 1.9], ['start' => 3.3, 'end' => 6, 'voice' => 1.2], ['start' => 9, 'end' => 9.5, 'voice' => 2.5]];
        $plan = DubTimeline::plan($items, 10);

        foreach ($plan as $i => $slot) {
            $this->assertGreaterThanOrEqual($slot['speak'], $slot['length'], 'A voice always fits inside its piece.');
            if (isset($plan[$i + 1])) {
                $this->assertEqualsWithDelta($plan[$i + 1]['begin'], $slot['begin'] + $slot['length'], 0.002, 'Pieces are back to back, so the picture is untouched.');
                $this->assertGreaterThanOrEqual($slot['begin'] + $slot['speak'] + DubTimeline::BREATH - 0.002, $plan[$i + 1]['begin'], 'Voices never overlap.');
            }
            $this->assertLessThanOrEqual($items[$i]['start'] + DubTimeline::PUSH + 0.2, $slot['begin'], 'A voice never drifts far from its speech.');
        }
        $last = end($plan);
        $this->assertEqualsWithDelta(10, $last['begin'] + $last['length'], 0.002, 'The last piece ends with the video.');
    }
}
