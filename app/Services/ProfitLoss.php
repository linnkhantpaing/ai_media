<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Profit & Loss: money in (approved payments minus completed refunds, counted when approved),
 * money out (AI and storage from the AI cost report, plus the running costs Admin enters) and the
 * net result per month, with how the profit is shared between the partners and what each partner
 * has already taken out. All money is MMK; USD and THB use the rates in AI & Storage Costs.
 */
class ProfitLoss
{
    public const CATEGORIES = ['server', 'domain', 'mail', 'marketing', 'salary', 'other'];

    public const RECURRENCES = ['monthly', 'once'];

    public const MAX_MONTHS = 24;

    public function __construct(private AiCostReport $costs, private AiCostSettings $prices) {}

    public function timezone(): string
    {
        return (string) (app(GeneralSettings::class)->current()['configuration']['timezone'] ?? config('app.timezone', 'UTC'));
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} first and last month (month starts, local time) */
    public function months(array $filters): array
    {
        $zone = $this->timezone();
        $current = CarbonImmutable::now($zone)->startOfMonth();
        [$from, $to] = match ($filters['range'] ?? '6') {
            'this' => [$current, $current],
            '3' => [$current->subMonths(2), $current],
            '12' => [$current->subMonths(11), $current],
            'year' => [$current->startOfYear(), $current],
            'custom' => [CarbonImmutable::createFromFormat('!Y-m', (string) $filters['from'], $zone), CarbonImmutable::createFromFormat('!Y-m', (string) $filters['to'], $zone)],
            default => [$current->subMonths(5), $current],
        };
        $to = $to->greaterThan($current) ? $current : $to;
        if ($from->greaterThan($to)) {
            throw ValidationException::withMessages(['from' => 'The first month must be before the last month.']);
        }
        if ($from->diffInMonths($to) >= self::MAX_MONTHS) {
            throw ValidationException::withMessages(['from' => 'Choose '.self::MAX_MONTHS.' months or fewer.']);
        }

        return [$from, $to];
    }

    public function build(array $filters): array
    {
        $zone = $this->timezone();
        [$from, $to] = $this->months($filters);
        $settings = $this->prices->current();
        $firstPaid = $this->firstPaid();
        $expenses = $this->expenseRows();
        $warnings = ['missing_models' => [], 'rates_missing' => false, 'unconverted' => []];
        $rows = [];
        for ($month = $from; $month <= $to; $month = $month->addMonth()) {
            $rows[] = $this->month($month, $month->addMonth(), $zone, $settings, $firstPaid, $expenses, $warnings);
        }
        $total = $this->sum($rows);
        $rangeStart = $from;
        $rangeEnd = $to->addMonth();
        $payments = $this->payments($rangeStart, $rangeEnd);
        $paidInRange = $payments->pluck('user_id')->unique();
        $aiUsers = collect($rows)->flatMap(fn (array $row) => array_keys($row['ai_users']))->unique();
        $freeUsers = $aiUsers->filter(fn ($id) => $id > 0 && ! (isset($firstPaid[$id]) && $firstPaid[$id] < $rangeEnd->utc()->toDateTimeString()));
        $packages = $payments->groupBy(fn ($p) => $p->purpose === 'topup' ? 'Top-up · '.$p->package : $p->package)
            ->map(fn ($group, $name) => ['name' => $name, 'topup' => $group->first()->purpose === 'topup', 'payments' => $group->count(),
                'customers' => $group->pluck('user_id')->unique()->count(), 'revenue_mmk' => round($group->sum('mmk'), 2)])
            ->sortByDesc('revenue_mmk')->values()->all();
        $share = $this->shareSettings();

        return [
            'range' => ['from' => $from->format('Y-m'), 'to' => $to->format('Y-m'), 'months' => count($rows), 'timezone' => $zone,
                'current' => CarbonImmutable::now($zone)->format('Y-m'), 'preset' => $filters['range'] ?? '6'],
            'summary' => $this->present($total),
            'months' => array_map(fn (array $row) => ['month' => $row['month'], ...$this->present($row)], $rows),
            'expense_by_category' => collect(self::CATEGORIES)->map(fn ($category) => ['category' => $category, 'mmk' => round($total['expense_categories'][$category] ?? 0, 2)])->filter(fn ($row) => $row['mmk'] > 0)->values()->all(),
            'customers' => [
                'paid' => $paidInRange->count(), 'free' => $freeUsers->count(),
                'revenue_per_paid' => $paidInRange->count() ? round($total['revenue'] / $paidInRange->count(), 2) : null,
                'ai_per_paid' => $paidInRange->count() ? round($total['ai_paid'] / $paidInRange->count(), 2) : null,
                'ai_per_free' => $freeUsers->count() ? round($total['ai_free'] / $freeUsers->count(), 2) : null,
            ],
            'packages' => $packages,
            'shares' => $this->shares($total['net'], $share),
            'partners' => $this->balances($share, $firstPaid, $expenses, $settings, $zone),
            'share_settings' => $share,
            'expenses' => $expenses->map(fn ($row) => $this->presentExpense($row, $settings))->all(),
            'payouts' => DB::table('partner_payouts')->orderByDesc('paid_on')->orderByDesc('id')->limit(50)->get()->map(fn ($row) => [
                'id' => (int) $row->id, 'partner_id' => $row->partner_id, 'partner_name' => $row->partner_name, 'amount_mmk' => $row->amount_minor / 100,
                'paid_on' => $row->paid_on, 'note' => $row->note])->all(),
            'warnings' => ['missing_models' => array_values(array_unique($warnings['missing_models'])), 'rates_missing' => $warnings['rates_missing'], 'unconverted' => array_values(array_unique($warnings['unconverted']))],
            'categories' => self::CATEGORIES,
            'currencies' => config('packages.currencies'),
            'refreshed_at' => now()->toIso8601String(),
        ];
    }

    private function month(CarbonImmutable $start, CarbonImmutable $end, string $zone, array $settings, array $firstPaid, $expenses, array &$warnings): array
    {
        $payments = $this->payments($start, $end);
        $refunds = DB::table('payment_refunds')->join('payment_transactions', 'payment_transactions.id', '=', 'payment_refunds.payment_transaction_id')
            ->where('payment_refunds.status', 'completed')->where('payment_refunds.completed_at', '>=', $start->utc())->where('payment_refunds.completed_at', '<', $end->utc())
            ->get(['payment_refunds.amount_minor', 'payment_transactions.currency']);
        $refund = 0.0;
        foreach ($refunds as $row) {
            $refund += $this->mmk($row->amount_minor / 100, $row->currency, $settings, $warnings);
        }
        $costs = $this->costs->totals($start, $end, $zone);
        $warnings['missing_models'] = [...$warnings['missing_models'], ...$costs['missing_models']];
        $paidBefore = $end->utc()->toDateTimeString();
        $aiPaid = 0.0;
        $aiFree = 0.0;
        foreach ($costs['ai_by_user'] as $userId => $mmk) {
            isset($firstPaid[$userId]) && $firstPaid[$userId] < $paidBefore ? $aiPaid += $mmk : $aiFree += $mmk;
        }
        $categories = [];
        foreach ($expenses as $expense) {
            if ($this->activeIn($expense, $start)) {
                $categories[$expense->category] = ($categories[$expense->category] ?? 0) + $this->mmk($expense->amount_minor / 100, $expense->currency, $settings, $warnings);
            }
        }

        return [
            'month' => $start->format('Y-m'),
            'package_revenue' => $payments->where('purpose', '!=', 'topup')->sum('mmk'), 'topup_revenue' => $payments->where('purpose', 'topup')->sum('mmk'),
            'refunds' => $refund, 'ai_paid' => $aiPaid, 'ai_free' => $aiFree, 'ai_check' => $costs['ai_check'], 'storage' => $costs['storage_mmk'],
            'expense_categories' => $categories, 'ai_users' => $costs['ai_by_user'],
        ] + $this->derive($payments->sum('mmk'), $refund, $aiPaid + $aiFree + $costs['ai_check'] + $costs['storage_mmk'], array_sum($categories));
    }

    private function derive(float $gross, float $refunds, float $variable, float $fixed): array
    {
        $revenue = $gross - $refunds;

        return ['revenue' => $revenue, 'variable' => $variable, 'fixed' => $fixed, 'net' => $revenue - $variable - $fixed];
    }

    private function sum(array $rows): array
    {
        $total = ['package_revenue' => 0.0, 'topup_revenue' => 0.0, 'refunds' => 0.0, 'ai_paid' => 0.0, 'ai_free' => 0.0, 'ai_check' => 0.0, 'storage' => 0.0, 'expense_categories' => []];
        foreach ($rows as $row) {
            foreach (['package_revenue', 'topup_revenue', 'refunds', 'ai_paid', 'ai_free', 'ai_check', 'storage'] as $key) {
                $total[$key] += $row[$key];
            }
            foreach ($row['expense_categories'] as $category => $mmk) {
                $total['expense_categories'][$category] = ($total['expense_categories'][$category] ?? 0) + $mmk;
            }
        }

        return $total + $this->derive($total['package_revenue'] + $total['topup_revenue'], $total['refunds'],
            $total['ai_paid'] + $total['ai_free'] + $total['ai_check'] + $total['storage'], array_sum($total['expense_categories']));
    }

    private function present(array $row): array
    {
        $round = fn (float $value) => round($value, 2);

        return ['package_revenue' => $round($row['package_revenue']), 'topup_revenue' => $round($row['topup_revenue']), 'refunds' => $round($row['refunds']),
            'revenue' => $round($row['revenue']), 'ai_paid' => $round($row['ai_paid']), 'ai_free' => $round($row['ai_free']), 'ai_check' => $round($row['ai_check']),
            'storage' => $round($row['storage']), 'variable' => $round($row['variable']), 'fixed' => $round($row['fixed']), 'net' => $round($row['net']),
            'margin' => $row['revenue'] > 0 ? round($row['net'] / $row['revenue'] * 100, 1) : null];
    }

    /** Approved payments in a range with their MMK value. */
    private function payments(CarbonImmutable $start, CarbonImmutable $end)
    {
        $settings = $this->prices->current();
        $ignored = [];

        return DB::table('payment_transactions')->where('status', 'approved')->where('approved_at', '>=', $start->utc())->where('approved_at', '<', $end->utc())
            ->get(['user_id', 'purpose', 'currency', 'expected_minor', 'received_minor', 'package_snapshot'])
            ->map(function ($row) use ($settings, &$ignored) {
                $snapshot = is_string($row->package_snapshot) ? json_decode($row->package_snapshot, true) : (array) $row->package_snapshot;
                $row->package = (string) (($snapshot['name'] ?? null) ?: 'Package');
                $row->mmk = $this->mmk(($row->received_minor ?? $row->expected_minor) / 100, $row->currency, $settings, $ignored);

                return $row;
            });
    }

    /** user id => first approval time (UTC), so a customer counts as paid from the month they first paid. */
    private function firstPaid(): array
    {
        return DB::table('payment_transactions')->where('status', 'approved')->groupBy('user_id')->selectRaw('user_id, MIN(approved_at) as first_at')
            ->pluck('first_at', 'user_id')->map(fn ($at) => CarbonImmutable::parse($at, 'UTC')->toDateTimeString())->all();
    }

    private function mmk(float $amount, string $currency, array $settings, array &$warnings): float
    {
        $value = $this->prices->toMmk($amount, $currency, $settings);
        if ($value === null) {
            $warnings['rates_missing'] = true;
            $warnings['unconverted'][] = strtoupper($currency);
        }

        return (float) ($value ?? 0.0);
    }

    private function expenseRows()
    {
        return DB::table('business_expenses')->orderByRaw("CASE recurrence WHEN 'monthly' THEN 0 ELSE 1 END")->orderByDesc('starts_on')->orderBy('name')->get();
    }

    private function activeIn(object $expense, CarbonImmutable $month): bool
    {
        $key = $month->format('Y-m');
        $first = substr((string) $expense->starts_on, 0, 7);
        if ($expense->recurrence === 'once') {
            return $first === $key;
        }
        $last = $expense->ends_on ? substr((string) $expense->ends_on, 0, 7) : null;

        return $first <= $key && ($last === null || $key <= $last);
    }

    private function presentExpense(object $row, array $settings): array
    {
        $ignored = [];

        return ['id' => (int) $row->id, 'name' => $row->name, 'category' => $row->category, 'amount' => $row->amount_minor / 100, 'currency' => $row->currency,
            'amount_mmk' => round($this->mmk($row->amount_minor / 100, $row->currency, $settings, $ignored), 2), 'recurrence' => $row->recurrence,
            'starts_on' => substr((string) $row->starts_on, 0, 10), 'ends_on' => $row->ends_on ? substr((string) $row->ends_on, 0, 10) : null,
            'active' => $this->activeIn($row, CarbonImmutable::now($this->timezone())->startOfMonth()), 'note' => $row->note];
    }

    // ── Partners & profit sharing ────────────────────────────────────────────────

    public function shareSettings(): array
    {
        $row = DB::table('profit_share_settings')->orderBy('id')->first();
        $stored = $row ? json_decode((string) $row->configuration, true) : [];

        return ['revision' => (int) ($row->revision ?? 0), 'reserve_percent' => (float) ($stored['reserve_percent'] ?? 0),
            'partners' => array_values(array_filter((array) ($stored['partners'] ?? []), 'is_array'))];
    }

    public function saveShares(User $actor, array $data): array
    {
        $partners = [];
        $total = 0.0;
        foreach ($data['partners'] as $partner) {
            $percent = round((float) $partner['percent'], 2);
            $total += $percent;
            $partners[] = ['id' => filled($partner['id'] ?? null) ? (string) $partner['id'] : (string) Str::uuid(), 'name' => trim((string) $partner['name']), 'percent' => $percent];
        }
        if (abs($total - 100) > 0.001) {
            throw ValidationException::withMessages(['partners' => 'The partner shares must add up to 100%.']);
        }

        return DB::transaction(function () use ($actor, $data, $partners): array {
            $row = DB::table('profit_share_settings')->orderBy('id')->lockForUpdate()->first();
            if ((int) ($row->revision ?? 0) !== (int) $data['revision']) {
                throw ValidationException::withMessages(['revision' => 'The partner shares were changed by someone else. Reload and try again.']);
            }
            $values = ['configuration' => json_encode(['reserve_percent' => round((float) $data['reserve_percent'], 2), 'partners' => $partners], JSON_THROW_ON_ERROR),
                'updated_by' => $actor->id, 'updated_at' => now()];
            $row ? DB::table('profit_share_settings')->where('id', $row->id)->update([...$values, 'revision' => $row->revision + 1])
                : DB::table('profit_share_settings')->insert([...$values, 'revision' => 1, 'created_at' => now()]);
            $this->audit($actor, 'profit.shares_saved', 'profit_shares', null, 'Partner shares', ['reserve_percent' => (float) $data['reserve_percent'],
                'partners' => array_map(fn ($p) => $p['name'].' '.$p['percent'].'%', $partners)]);

            return $this->shareSettings();
        });
    }

    /** A loss is not shared; a profit is first reduced by the reserve, then split by the shares. */
    private function shares(float $net, array $settings): array
    {
        $profit = max(0.0, $net);
        $reserve = $profit * $settings['reserve_percent'] / 100;

        return ['net' => round($net, 2), 'reserve' => round($reserve, 2), 'distributable' => round($profit - $reserve, 2),
            'partners' => array_map(fn (array $p) => ['id' => $p['id'], 'name' => $p['name'], 'percent' => $p['percent'],
                'mmk' => round(($profit - $reserve) * $p['percent'] / 100, 2)], $settings['partners'])];
    }

    /** Each partner's share of the all-time profit, what they took out, and what is left. */
    private function balances(array $settings, array $firstPaid, $expenses, array $prices, string $zone): array
    {
        $current = CarbonImmutable::now($zone)->startOfMonth();
        $starts = array_filter([
            DB::table('payment_transactions')->where('status', 'approved')->min('approved_at'),
            DB::table('business_expenses')->min('starts_on'),
            DB::table('ai_usage_daily')->min('day'),
            DB::table('ai_usage_events')->min('created_at'),
        ]);
        $first = $starts ? CarbonImmutable::parse(min($starts), $zone)->startOfMonth() : $current;
        $first = $first->greaterThan($current) ? $current : $first;
        $warnings = ['missing_models' => [], 'rates_missing' => false, 'unconverted' => []];
        $net = 0.0;
        for ($month = $first; $month <= $current; $month = $month->addMonth()) {
            $net += $this->month($month, $month->addMonth(), $zone, $prices, $firstPaid, $expenses, $warnings)['net'];
        }
        $shares = $this->shares($net, $settings);
        $paid = DB::table('partner_payouts')->groupBy('partner_id')->selectRaw('partner_id, SUM(amount_minor) as minor')->pluck('minor', 'partner_id');

        return ['since' => $first->format('Y-m'), 'net' => round($net, 2), 'reserve' => $shares['reserve'], 'distributable' => $shares['distributable'],
            'items' => array_map(fn (array $p) => [...$p, 'paid' => round(($paid[$p['id']] ?? 0) / 100, 2),
                'available' => round($p['mmk'] - ($paid[$p['id']] ?? 0) / 100, 2)], $shares['partners'])];
    }

    public function recordPayout(User $actor, array $data): void
    {
        $partner = collect($this->shareSettings()['partners'])->firstWhere('id', $data['partner_id']);
        if (! $partner) {
            throw ValidationException::withMessages(['partner_id' => 'Choose a partner from the partner list.']);
        }
        $id = DB::table('partner_payouts')->insertGetId(['partner_id' => $partner['id'], 'partner_name' => $partner['name'], 'amount_minor' => (int) round((float) $data['amount'] * 100),
            'paid_on' => $data['paid_on'], 'note' => $data['note'] ?? null, 'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->audit($actor, 'profit.payout_recorded', 'partner_payout', (string) $id, $partner['name'], ['amount_mmk' => (float) $data['amount'], 'paid_on' => $data['paid_on']]);
    }

    public function deletePayout(User $actor, int $id): void
    {
        $row = DB::table('partner_payouts')->find($id);
        abort_unless($row, 404);
        DB::table('partner_payouts')->where('id', $id)->delete();
        $this->audit($actor, 'profit.payout_deleted', 'partner_payout', (string) $id, $row->partner_name, ['amount_mmk' => $row->amount_minor / 100, 'paid_on' => $row->paid_on]);
    }

    // ── Running costs ───────────────────────────────────────────────────────────

    public function saveExpense(User $actor, array $data, ?int $id = null): void
    {
        $values = ['name' => trim($data['name']), 'category' => $data['category'], 'amount_minor' => (int) round((float) $data['amount'] * 100), 'currency' => $data['currency'],
            'recurrence' => $data['recurrence'], 'starts_on' => $data['starts_on'], 'ends_on' => $data['recurrence'] === 'monthly' ? ($data['ends_on'] ?? null) : null,
            'note' => $data['note'] ?? null, 'updated_by' => $actor->id, 'updated_at' => now()];
        if ($id === null) {
            $id = DB::table('business_expenses')->insertGetId([...$values, 'created_by' => $actor->id, 'created_at' => now()]);
            $action = 'profit.expense_created';
        } else {
            abort_unless(DB::table('business_expenses')->where('id', $id)->update($values) || DB::table('business_expenses')->where('id', $id)->exists(), 404);
            $action = 'profit.expense_updated';
        }
        $this->audit($actor, $action, 'business_expense', (string) $id, $values['name'], ['category' => $values['category'], 'amount' => (float) $data['amount'],
            'currency' => $values['currency'], 'recurrence' => $values['recurrence'], 'starts_on' => $values['starts_on'], 'ends_on' => $values['ends_on']]);
    }

    public function deleteExpense(User $actor, int $id): void
    {
        $row = DB::table('business_expenses')->find($id);
        abort_unless($row, 404);
        DB::table('business_expenses')->where('id', $id)->delete();
        $this->audit($actor, 'profit.expense_deleted', 'business_expense', (string) $id, $row->name, ['amount' => $row->amount_minor / 100, 'currency' => $row->currency]);
    }

    private function audit(User $actor, string $action, string $type, ?string $id, string $label, array $details): void
    {
        app(AuditTrail::class)->record('profit', (string) Str::uuid(), 'payments', $action, 'success', $actor->id, $type, $id, $label, $details);
    }
}
