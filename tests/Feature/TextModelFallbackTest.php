<?php

namespace Tests\Feature;

use App\Exceptions\MediaFailure;
use App\Models\User;
use App\Services\Media\GeminiClient;
use App\Services\Media\ProviderSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TextModelFallbackTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'server-key-for-testing-only-1234';

    protected function setUp(): void
    {
        parent::setUp();
        config(['media.gemini_key' => self::KEY, 'media.gemini_model' => 'gemini-main-flash', 'media.gemini_tts_model' => 'gemini-main-tts']);
        Http::preventStrayRequests();
        $settings = app(ProviderSettings::class);
        $settings->save([...$settings->current(), 'text_models' => ['gemini-main-flash', 'gemini-backup-flash', 'gemini-older-flash']], 0, User::factory()->create(['is_admin' => true])->id);
    }

    private function answer(string $text): array
    {
        return ['steps' => [['type' => 'model_output', 'content' => [['type' => 'text', 'text' => json_encode(['text' => $text])]]]]];
    }

    private function daily(): array
    {
        return ['error' => ['details' => [['violations' => [['quotaId' => 'GenerateRequestsPerDayPerProjectPerModel']]]]]];
    }

    public function test_a_text_model_at_its_daily_limit_hands_over_to_the_next_and_returns_after_the_reset(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 20:00:00', 'America/Los_Angeles'));
        $exhausted = true;
        Http::fake(function ($request) use (&$exhausted) {
            return $exhausted && $request['model'] === 'gemini-main-flash' ? Http::response($this->daily(), 429) : Http::response($this->answer('from '.$request['model']));
        });

        $this->assertSame('from gemini-backup-flash', app(GeminiClient::class)->shorten('line', 2));
        // While the main model waits for its reset it is not asked again.
        $this->assertSame('from gemini-backup-flash', app(GeminiClient::class)->shorten('line', 2));
        $this->assertSame(1, collect(Http::recorded())->filter(fn ($pair): bool => $pair[0]['model'] === 'gemini-main-flash')->count());

        // After Google's reset the main model is used again.
        $this->travel(5)->hours();
        $exhausted = false;
        $this->assertSame('from gemini-main-flash', app(GeminiClient::class)->shorten('line', 2));
    }

    public function test_a_per_minute_limit_also_moves_text_to_the_next_model_at_once(): void
    {
        Http::fake(fn ($request) => $request['model'] === 'gemini-main-flash'
            ? Http::response(['error' => ['details' => [['retryDelay' => '40s']]]], 429)
            : Http::response($this->answer('from '.$request['model'])));

        $this->assertSame('from gemini-backup-flash', app(GeminiClient::class)->shorten('line', 2));
    }

    public function test_the_job_waits_only_when_every_text_model_is_limited_and_for_the_first_to_free_up(): void
    {
        Cache::put(GeminiClient::quotaKey(self::KEY, 'gemini-main-flash'), now()->timestamp + 300, 300);
        Cache::put(GeminiClient::quotaKey(self::KEY, 'gemini-backup-flash'), now()->timestamp + 90, 90);
        Cache::put(GeminiClient::quotaKey(self::KEY, 'gemini-older-flash'), now()->timestamp + 600, 600);
        Http::fake();

        try {
            app(GeminiClient::class)->shorten('line', 2);
            $this->fail('The limits were ignored.');
        } catch (MediaFailure $failure) {
            $this->assertSame(['provider_rate_limit', true], [$failure->reason, $failure->retryable]);
            $this->assertEqualsWithDelta(90, $failure->retryAfter, 2);
        }
        Http::assertNothingSent();
    }

    public function test_built_in_fallbacks_are_used_without_the_admin_adding_them_and_a_retired_model_is_skipped(): void
    {
        config(['media.auto_text_fallbacks' => ['gemini-backup-flash', 'gemini-auto-flash']]);
        $settings = app(ProviderSettings::class);
        $settings->save([...$settings->current(), 'text_models' => ['gemini-main-flash']], $settings->revision(), User::factory()->create(['is_admin' => true])->id);
        $this->assertSame(['gemini-main-flash', 'gemini-backup-flash', 'gemini-auto-flash'], $settings->textModels());
        $this->assertSame(['gemini-backup-flash', 'gemini-auto-flash'], $settings->present()['auto_text_fallbacks']);

        // The main model is at its limit and Google no longer offers the first fallback.
        Http::fake(fn ($request) => match ($request['model']) {
            'gemini-main-flash' => Http::response($this->daily(), 429),
            'gemini-backup-flash' => Http::response(['error' => ['code' => 404]], 404),
            default => Http::response($this->answer('from '.$request['model'])),
        });
        $this->assertSame('from gemini-auto-flash', app(GeminiClient::class)->shorten('line', 2));
        $this->assertSame('from gemini-auto-flash', app(GeminiClient::class)->shorten('line', 2));
        Http::assertSentCount(4);
    }
}
