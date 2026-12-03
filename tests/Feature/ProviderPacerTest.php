<?php

namespace Tests\Feature;

use App\Exceptions\MediaFailure;
use App\Services\Media\ProviderPacer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProviderPacerTest extends TestCase
{
    use RefreshDatabase;

    public function test_requests_to_a_model_are_spaced_to_its_rate_and_a_long_line_releases_the_job(): void
    {
        $slept = [];
        $pacer = new ProviderPacer(function (float $seconds) use (&$slept): void {
            $slept[] = $seconds;
        });
        // 60 requests per minute = one per second: the first goes now, the next ones wait their turn.
        $pacer->wait('gemini-tts', 60);
        $pacer->wait('gemini-tts', 60);
        $pacer->wait('gemini-tts', 60);
        $this->assertCount(2, $slept);
        $this->assertEqualsWithDelta(1.0, $slept[0], 0.2);
        $this->assertEqualsWithDelta(2.0, $slept[1], 0.2);
        // Another model has its own line; 0 means no pacing.
        $pacer->wait('gemini-flash', 60);
        $pacer->wait('gemini-flash', 0);
        $this->assertCount(2, $slept);

        // A line longer than the sleep limit hands the job back to the queue without taking a slot.
        $slow = new ProviderPacer(fn () => null);
        $slow->wait('gemini-slow', 1);
        $slow->wait('gemini-slow', 1);
        try {
            $slow->wait('gemini-slow', 1);
            $this->fail('A long wait slept inside the job.');
        } catch (MediaFailure $failure) {
            $this->assertSame(['provider_rate_limit', true], [$failure->reason, $failure->retryable]);
            $this->assertEqualsWithDelta(120, $failure->retryAfter, 2);
        }
        $this->assertEqualsWithDelta(120, $slow->reserve('gemini-slow', 1), 2);
    }
}
