<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\ProfitLoss;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ProfitLossController extends Controller
{
    public function index(Request $request, ProfitLoss $report): Response|JsonResponse
    {
        $filters = $request->validate(['range' => ['nullable', Rule::in(['this', '3', '6', '12', 'year', 'custom'])],
            'from' => ['required_if:range,custom', 'nullable', 'date_format:Y-m'], 'to' => ['required_if:range,custom', 'nullable', 'date_format:Y-m']]);
        $filters['range'] ??= '6';
        $data = $report->build($filters);
        if ($request->wantsJson()) {
            return response()->json($data);
        }

        return Inertia::render('admin/profit-loss', ['report' => $data, 'endpoints' => [
            'index' => route('admin.profit.index', absolute: false),
            'expenses' => route('admin.profit.expenses.store', absolute: false),
            'expense' => route('admin.profit.expenses.update', ['expense' => 'ID'], false),
            'shares' => route('admin.profit.shares', absolute: false),
            'payouts' => route('admin.profit.payouts.store', absolute: false),
            'payout' => route('admin.profit.payouts.destroy', ['payout' => 'ID'], false),
            'costs' => route('admin.costs.index', absolute: false),
            'revenue' => route('admin.revenue.index', absolute: false),
        ]]);
    }

    public function storeExpense(Request $request, ProfitLoss $report): JsonResponse
    {
        $report->saveExpense($request->user('admin'), $this->expense($request));

        return response()->json(['ok' => true], 201);
    }

    public function updateExpense(Request $request, int $expense, ProfitLoss $report): JsonResponse
    {
        $report->saveExpense($request->user('admin'), $this->expense($request), $expense);

        return response()->json(['ok' => true]);
    }

    public function destroyExpense(Request $request, int $expense, ProfitLoss $report): JsonResponse
    {
        $report->deleteExpense($request->user('admin'), $expense);

        return response()->json(['ok' => true]);
    }

    public function saveShares(Request $request, ProfitLoss $report): JsonResponse
    {
        $data = $request->validate(['revision' => ['required', 'integer', 'min:0'], 'reserve_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'partners' => ['required', 'array', 'min:1', 'max:10'], 'partners.*.id' => ['nullable', 'string', 'max:40'],
            'partners.*.name' => ['required', 'string', 'max:120', 'distinct:ignore_case'], 'partners.*.percent' => ['required', 'numeric', 'min:0', 'max:100']]);

        return response()->json($report->saveShares($request->user('admin'), $data));
    }

    public function storePayout(Request $request, ProfitLoss $report): JsonResponse
    {
        $data = $request->validate(['partner_id' => ['required', 'string', 'max:40'], 'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999', 'regex:/^\d+(\.\d{1,2})?$/D'],
            'paid_on' => ['required', 'date', 'before_or_equal:today'], 'note' => ['nullable', 'string', 'max:500']]);
        $report->recordPayout($request->user('admin'), $data);

        return response()->json(['ok' => true], 201);
    }

    public function destroyPayout(Request $request, int $payout, ProfitLoss $report): JsonResponse
    {
        $report->deletePayout($request->user('admin'), $payout);

        return response()->json(['ok' => true]);
    }

    private function expense(Request $request): array
    {
        return $request->validate(['name' => ['required', 'string', 'max:120'], 'category' => ['required', Rule::in(ProfitLoss::CATEGORIES)],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:9999999999', 'regex:/^\d+(\.\d{1,2})?$/D'], 'currency' => ['required', Rule::in(config('packages.currencies'))],
            'recurrence' => ['required', Rule::in(ProfitLoss::RECURRENCES)], 'starts_on' => ['required', 'date'],
            'ends_on' => ['nullable', 'date', 'after_or_equal:starts_on'], 'note' => ['nullable', 'string', 'max:500']]);
    }
}
