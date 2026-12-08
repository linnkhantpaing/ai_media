<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ErrorLogs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Admin → Operations → Error Logs: the server's log files read from the admin area, newest first,
 * filtered by level and searched by text or a job's run id, with keys and passwords hidden.
 */
class ErrorLogsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->storage = sys_get_temp_dir().DIRECTORY_SEPARATOR.'zatlan-logs-'.bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->storage.'/logs');
        $this->app->useStoragePath($this->storage);
        $now = now()->format('Y-m-d H:i:s');
        $old = now()->subDays(3)->format('Y-m-d H:i:s');
        File::put($this->storage.'/logs/laravel.log', implode("\n", [
            "[$old] production.INFO: Worker started {\"queues\":\"media\"} []",
            "[$old] production.ERROR: Old failure {\"run\":\"run-old\"} []",
            "[$now] production.WARNING: Media tool failed. {\"tool\":\"ffmpeg\",\"exit_code\":1,\"error\":\"Invalid data found\",\"run\":\"9f0c1a2b-run\",\"project\":\"p-123\"} []",
            "[$now] production.ERROR: Gemini call failed with key AIzaSyA1234567890abcdefghijklmnop password=hunter2 {\"exception\":\"[object] (RuntimeException(code: 0): Boom at /app/x.php:10)\\n[stacktrace]\\n#0 /app/y.php(5): go()\\n#1 {main}\\n\",\"run\":\"9f0c1a2b-run\",\"api_key\":\"secret-value\"} []",
            "[$now] production.ERROR: Plain failure without context",
            '#0 /app/z.php(1): trace line',
            '',
        ]));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);
        parent::tearDown();
    }

    public function test_admin_sees_errors_newest_first_with_secrets_hidden(): void
    {
        $this->actingAs($this->admin, 'admin')->get('/admin/operations/logs')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('admin/error-logs')
                ->where('initial.filters.level', 'errors')
                ->where('initial.pagination.total', 3)
                ->where('initial.summary.errors', 2)
                ->where('initial.summary.warnings', 1)
                ->where('initial.entries.0.message', 'Plain failure without context')
                ->where('initial.entries.0.trace', '#0 /app/z.php(1): trace line')
                ->where('initial.entries.1.refs.run', '9f0c1a2b-run'));

        $json = $this->getJson('/admin/operations/logs?level=errors')->assertOk()->json();
        $entry = $json['entries'][1];
        $this->assertStringNotContainsString('AIzaSyA1234567890', $entry['message']);
        $this->assertStringNotContainsString('hunter2', $entry['message']);
        $this->assertStringNotContainsString('secret-value', (string) $entry['context']);
        $this->assertStringContainsString('RuntimeException', (string) $entry['context']);
        $this->assertStringContainsString('#0 /app/y.php(5): go()', (string) $entry['trace']);
        $this->assertArrayNotHasKey('file', $json['sources'][0]);
    }

    public function test_a_job_is_traced_by_its_run_id_across_levels(): void
    {
        $this->actingAs($this->admin, 'admin');
        $json = $this->getJson('/admin/operations/logs?q=9f0c1a2b-run')->assertOk()->json();
        $this->assertSame('all', $json['filters']['level']);
        $this->assertSame(2, $json['pagination']['total']);
        $this->assertSame(['warning', 'error'], array_reverse(array_column($json['entries'], 'level')));
        $this->assertSame('ffmpeg', $json['entries'][1]['refs']['tool']);
        $this->assertSame('Invalid data found', $json['entries'][1]['reason'], 'The cause shows in the list without opening the entry.');

        $this->getJson('/admin/operations/logs?level=warnings')->assertOk()->assertJsonPath('pagination.total', 1);
        $this->getJson('/admin/operations/logs?level=all')->assertOk()->assertJsonPath('pagination.total', 5);
        $this->getJson('/admin/operations/logs?source=../../etc/passwd')->assertUnprocessable();
    }

    public function test_extra_logs_are_read_only_when_listed(): void
    {
        File::put($this->storage.'/worker.log', "2026-12-08 14:13:00,100 INFO spawned\n2026-12-08 14:13:05,100 WARN exited: media-worker (exit status 1)\n");
        $this->actingAs($this->admin, 'admin');
        $this->assertCount(1, $this->getJson('/admin/operations/logs')->json('sources'));

        config(['operations.extra_logs' => [$this->storage.'/worker.log']]);
        $key = ErrorLogs::key((string) realpath($this->storage.'/worker.log'));
        $json = $this->getJson('/admin/operations/logs?level=all&source='.$key)->assertOk()->json();
        $this->assertCount(2, $json['sources']);
        $this->assertSame('worker.log', $json['source']['name']);
        $this->assertSame('error', $json['entries'][0]['level']);
        $this->assertSame('info', $json['entries'][1]['level']);
    }

    public function test_an_exception_written_by_laravel_is_split_into_message_context_and_trace(): void
    {
        $now = now()->format('Y-m-d H:i:s');
        File::put($this->storage.'/logs/laravel.log', "[$now] production.ERROR: Database is locked {\"run\":\"r-1\",\"exception\":\"[object] (RuntimeException(code: 0): Database is locked at /app/a.php:65)\n[stacktrace]\n#0 /app/b.php(10): run()\n#1 {main}\n\"} \n");
        $entry = $this->actingAs($this->admin, 'admin')->getJson('/admin/operations/logs')->assertOk()->json('entries.0');
        $this->assertSame('Database is locked', $entry['message']);
        $this->assertSame('r-1', $entry['refs']['run']);
        $this->assertStringContainsString('RuntimeException(code: 0): Database is locked at /app/a.php:65', $entry['context']);
        $this->assertSame("#0 /app/b.php(10): run()\n#1 {main}", $entry['trace']);
    }

    public function test_customers_cannot_open_error_logs(): void
    {
        $customer = User::factory()->create(['is_admin' => false]);
        $this->actingAs($customer)->get('/admin/operations/logs')->assertRedirect();
        $this->actingAs($customer)->getJson('/admin/operations/logs')->assertUnauthorized();
    }

    public function test_redaction_masks_common_secrets(): void
    {
        $masked = ErrorLogs::redact('https://x.test/a?key=AIzaSyZZZZZZZZZZZZZZZZZZZZZZZZ&b=1 Authorization: Bearer abcdefghijkl "password":"p@ss" X-Amz-Signature=deadbeef');
        foreach (['ZZZZZZZZ', 'abcdefghijkl', 'p@ss', 'deadbeef'] as $secret) {
            $this->assertStringNotContainsString($secret, $masked);
        }
        $this->assertStringContainsString('b=1', $masked);
    }
}
