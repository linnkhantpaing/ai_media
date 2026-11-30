<?php

namespace Tests\Feature;

use App\Models\PaymentMethod;
use App\Models\PaymentTransaction;
use App\Models\User;
use App\Services\AiCostSettings;
use App\Services\ProfitLoss;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Profit & Loss: revenue counted when approved (minus refunds), AI and storage costs split by
 * free and paying customers, monthly and one-time running costs, and partner profit shares with
 * payouts.
 */
class ProfitLossTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(now()->setDate(2026, 11, 15)->setTime(12, 0));
        $this->admin = User::factory()->create(['is_admin' => true]);
        // 1M input tokens = $1 and 1 USD = 4000 Ks, so 1M input tokens cost 4000 Ks.
        app(AiCostSettings::class)->save($this->admin, ['revision' => 0, 'storage_gb_month' => '0', 'usd_mmk' => '4000', 'thb_mmk' => '120',
            'models' => ['gemini-test' => ['input' => '1', 'audio_input' => '1', 'cached' => null, 'output' => '10']]]);
    }

    private function payment(User $user, int $mmk, string $at, string $purpose = 'new', string $currency = 'MMK'): PaymentTransaction
    {
        return PaymentTransaction::factory()->create(['user_id' => $user->id, 'currency' => $currency, 'received_minor' => $mmk * 100, 'expected_minor' => $mmk * 100,
            'status' => 'approved', 'approved_at' => $at, 'purpose' => $purpose, 'package_snapshot' => ['name' => $purpose === 'topup' ? 'Minutes' : 'Pro'],
            'payment_method_id' => PaymentMethod::factory()->create(['currency' => $currency])->id]);
    }

    private function ai(?User $user, int $millionTokens, string $at, string $context = 'analysis'): void
    {
        DB::table('ai_usage_events')->insert(['user_id' => $user?->id, 'media_project_id' => null, 'media_run_id' => null, 'context' => $context, 'operation' => 'translate',
            'model' => 'gemini-test', 'input_tokens' => $millionTokens * 1_000_000, 'audio_input_tokens' => 0, 'cached_tokens' => 0, 'output_tokens' => 0, 'thought_tokens' => 0,
            'total_tokens' => $millionTokens * 1_000_000, 'created_at' => $at]);
    }

    private function month(array $report, string $key): array
    {
        return collect($report['months'])->firstWhere('month', $key);
    }

    public function test_monthly_statement_counts_revenue_refunds_ai_and_running_costs(): void
    {
        $paying = User::factory()->create(['is_admin' => false]);
        $free = User::factory()->create(['is_admin' => false]);
        $payment = $this->payment($paying, 100000, '2026-10-10 10:00:00');
        $this->payment($paying, 20000, '2026-11-05 10:00:00', 'topup');
        DB::table('payment_refunds')->insert(['payment_transaction_id' => $payment->id, 'amount_minor' => 1000000, 'status' => 'completed', 'completed_at' => '2026-11-06 10:00:00',
            'created_at' => now(), 'updated_at' => now()] + $this->refundExtras());
        $this->ai($paying, 2, '2026-11-07 10:00:00');
        $this->ai($free, 1, '2026-11-07 10:00:00');
        $this->ai($free, 1, '2026-10-07 10:00:00');
        $this->ai(null, 1, '2026-11-08 10:00:00', 'check');

        $this->actingAs($this->admin, 'admin');
        $this->postJson('/admin/reports/profit-loss/expenses', ['name' => 'VPS', 'category' => 'server', 'amount' => '30000', 'currency' => 'MMK', 'recurrence' => 'monthly', 'starts_on' => '2026-10-01'])->assertCreated();
        $this->postJson('/admin/reports/profit-loss/expenses', ['name' => 'Domain', 'category' => 'domain', 'amount' => '10', 'currency' => 'USD', 'recurrence' => 'once', 'starts_on' => '2026-11-03'])->assertCreated();
        $this->postJson('/admin/reports/profit-loss/expenses', ['name' => 'Old host', 'category' => 'server', 'amount' => '5000', 'currency' => 'MMK', 'recurrence' => 'monthly', 'starts_on' => '2026-08-01', 'ends_on' => '2026-09-01'])->assertCreated();
        $this->postJson('/admin/reports/profit-loss/expenses', ['name' => '', 'category' => 'rent', 'amount' => '0', 'currency' => 'EUR', 'recurrence' => 'weekly', 'starts_on' => 'x'])
            ->assertUnprocessable()->assertJsonValidationErrors(['name', 'category', 'amount', 'currency', 'recurrence', 'starts_on']);

        $report = app(ProfitLoss::class)->build(['range' => '3']);
        $this->assertSame(['2026-09', '2026-10', '2026-11'], array_column($report['months'], 'month'));
        $october = $this->month($report, '2026-10');
        $november = $this->month($report, '2026-11');
        // October: 100,000 revenue − free-customer AI 4,000 − VPS 30,000.
        $this->assertEqualsWithDelta(100000, $october['revenue'], 0.01);
        $this->assertEqualsWithDelta(4000, $october['ai_free'], 0.01);
        $this->assertEqualsWithDelta(30000, $october['fixed'], 0.01);
        $this->assertEqualsWithDelta(66000, $october['net'], 0.01);
        // November: 20,000 top-up − 10,000 refund; AI paying 8,000 + free 4,000 + admin test 4,000; VPS 30,000 + domain $10 = 40,000.
        $this->assertEqualsWithDelta(20000, $november['topup_revenue'], 0.01);
        $this->assertEqualsWithDelta(10000, $november['refunds'], 0.01);
        $this->assertEqualsWithDelta(10000, $november['revenue'], 0.01);
        $this->assertEqualsWithDelta(8000, $november['ai_paid'], 0.01);
        $this->assertEqualsWithDelta(4000, $november['ai_free'], 0.01);
        $this->assertEqualsWithDelta(4000, $november['ai_check'], 0.01);
        $this->assertEqualsWithDelta(70000, $november['fixed'], 0.01);
        $this->assertEqualsWithDelta(10000 - 16000 - 70000, $november['net'], 0.01);
        // September only has the old host, which ran August to September.
        $this->assertEqualsWithDelta(5000, $this->month($report, '2026-09')['fixed'], 0.01);
        $this->assertEqualsWithDelta(110000, $report['summary']['revenue'], 0.01);
        $this->assertEqualsWithDelta(105000, $report['summary']['fixed'], 0.01);
        $this->assertSame(['paid' => 1, 'free' => 1], array_intersect_key($report['customers'], ['paid' => 0, 'free' => 0]));
        $this->assertSame(['server', 'domain'], array_column($report['expense_by_category'], 'category'));
        $this->assertSame(['Pro', 'Top-up · Minutes'], array_column($report['packages'], 'name'));
        $this->assertTrue(DB::table('audit_events')->where('action', 'profit.expense_created')->exists());
    }

    public function test_custom_month_range_is_checked(): void
    {
        $this->actingAs($this->admin, 'admin');
        $this->getJson('/admin/reports/profit-loss?range=custom&from=2026-06&to=2026-08')->assertOk()->assertJsonPath('range.months', 3)->assertJsonPath('range.from', '2026-06');
        $this->getJson('/admin/reports/profit-loss?range=custom&from=2026-09&to=2026-08')->assertUnprocessable()->assertJsonValidationErrors('from');
        $this->getJson('/admin/reports/profit-loss?range=custom&from=2023-01&to=2026-08')->assertUnprocessable()->assertJsonValidationErrors('from');
        $this->getJson('/admin/reports/profit-loss?range=custom&from=2026-09&to=2027-05')->assertOk()->assertJsonPath('range.to', '2026-11');
        $this->getJson('/admin/reports/profit-loss?range=custom&from=bad')->assertUnprocessable();
    }

    public function test_profit_is_shared_after_the_reserve_and_payouts_lower_the_balance(): void
    {
        $paying = User::factory()->create(['is_admin' => false]);
        $this->payment($paying, 100000, '2026-11-02 10:00:00');
        $this->actingAs($this->admin, 'admin');
        $this->putJson('/admin/reports/profit-loss/shares', ['revision' => 0, 'reserve_percent' => 20, 'partners' => [['name' => 'Zin', 'percent' => 60], ['name' => 'Friend', 'percent' => 30]]])
            ->assertUnprocessable()->assertJsonValidationErrors('partners');
        $this->putJson('/admin/reports/profit-loss/shares', ['revision' => 0, 'reserve_percent' => 20, 'partners' => [['name' => 'Zin', 'percent' => 60], ['name' => 'Friend', 'percent' => 40]]])->assertOk();
        $this->putJson('/admin/reports/profit-loss/shares', ['revision' => 0, 'reserve_percent' => 0, 'partners' => [['name' => 'Zin', 'percent' => 100]]])->assertUnprocessable()->assertJsonValidationErrors('revision');

        $report = app(ProfitLoss::class)->build(['range' => 'this']);
        $zin = collect($report['shares']['partners'])->firstWhere('name', 'Zin');
        $this->assertEqualsWithDelta(20000, $report['shares']['reserve'], 0.01);
        $this->assertEqualsWithDelta(48000, $zin['mmk'], 0.01);

        $this->postJson('/admin/reports/profit-loss/payouts', ['partner_id' => 'nobody', 'amount' => '100', 'paid_on' => '2026-11-10'])->assertUnprocessable()->assertJsonValidationErrors('partner_id');
        $this->postJson('/admin/reports/profit-loss/payouts', ['partner_id' => $zin['id'], 'amount' => '15000', 'paid_on' => '2026-12-30'])->assertUnprocessable()->assertJsonValidationErrors('paid_on');
        $this->postJson('/admin/reports/profit-loss/payouts', ['partner_id' => $zin['id'], 'amount' => '15000', 'paid_on' => '2026-11-10', 'note' => 'Cash'])->assertCreated();

        $report = app(ProfitLoss::class)->build(['range' => 'this']);
        $balance = collect($report['partners']['items'])->firstWhere('name', 'Zin');
        $this->assertEqualsWithDelta(48000, $balance['mmk'], 0.01);
        $this->assertEqualsWithDelta(15000, $balance['paid'], 0.01);
        $this->assertEqualsWithDelta(33000, $balance['available'], 0.01);
        $this->assertSame('Cash', $report['payouts'][0]['note']);

        $this->deleteJson('/admin/reports/profit-loss/payouts/'.$report['payouts'][0]['id'])->assertOk();
        $this->assertSame(0, DB::table('partner_payouts')->count());
        $this->assertTrue(DB::table('audit_events')->where('action', 'profit.payout_deleted')->exists());
    }

    public function test_a_loss_is_not_shared(): void
    {
        $this->actingAs($this->admin, 'admin');
        $this->putJson('/admin/reports/profit-loss/shares', ['revision' => 0, 'reserve_percent' => 0, 'partners' => [['name' => 'Zin', 'percent' => 50], ['name' => 'Friend', 'percent' => 50]]])->assertOk();
        $this->postJson('/admin/reports/profit-loss/expenses', ['name' => 'VPS', 'category' => 'server', 'amount' => '30000', 'currency' => 'MMK', 'recurrence' => 'monthly', 'starts_on' => '2026-11-01'])->assertCreated();
        $report = app(ProfitLoss::class)->build(['range' => 'this']);
        $this->assertEqualsWithDelta(-30000, $report['summary']['net'], 0.01);
        $this->assertSame([0.0, 0.0], array_map('floatval', array_column($report['shares']['partners'], 'mmk')));
    }

    public function test_admin_page_renders_and_expenses_can_be_edited_and_deleted(): void
    {
        $this->actingAs($this->admin, 'admin');
        $this->postJson('/admin/reports/profit-loss/expenses', ['name' => 'Mail', 'category' => 'mail', 'amount' => '5000', 'currency' => 'MMK', 'recurrence' => 'monthly', 'starts_on' => '2026-11-01'])->assertCreated();
        $id = DB::table('business_expenses')->value('id');
        $this->putJson('/admin/reports/profit-loss/expenses/'.$id, ['name' => 'Mail Pro', 'category' => 'mail', 'amount' => '7000', 'currency' => 'MMK', 'recurrence' => 'once', 'starts_on' => '2026-11-02', 'ends_on' => '2026-12-01'])->assertOk();
        $row = DB::table('business_expenses')->find($id);
        $this->assertSame(['Mail Pro', 700000, 'once', null], [$row->name, (int) $row->amount_minor, $row->recurrence, $row->ends_on]);
        $this->get('/admin/reports/profit-loss')->assertOk()->assertInertia(fn (Assert $page) => $page->component('admin/profit-loss')
            ->where('report.expenses.0.name', 'Mail Pro')->where('report.summary.fixed', 7000));
        $this->deleteJson('/admin/reports/profit-loss/expenses/'.$id)->assertOk();
        $this->deleteJson('/admin/reports/profit-loss/expenses/'.$id)->assertNotFound();

        $customer = User::factory()->create(['is_admin' => false]);
        $this->actingAs($customer)->get('/admin/reports/profit-loss')->assertForbidden();
    }

    private function refundExtras(): array
    {
        $columns = collect(DB::getSchemaBuilder()->getColumns('payment_refunds'))->keyBy('name');
        $extra = [];
        foreach ($columns as $name => $column) {
            if (! $column['nullable'] && $column['default'] === null && ! in_array($name, ['id', 'payment_transaction_id', 'amount_minor', 'status', 'completed_at', 'created_at', 'updated_at'], true)) {
                $extra[$name] = str_contains((string) $column['type_name'], 'int') ? 1 : 'x';
            }
        }

        return $extra;
    }
}
