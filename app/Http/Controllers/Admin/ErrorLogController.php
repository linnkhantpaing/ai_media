<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\ErrorLogs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ErrorLogController extends Controller
{
    public function index(Request $request, ErrorLogs $logs): Response|JsonResponse
    {
        $input = $request->validate([
            'source' => ['nullable', 'string', 'regex:/^[0-9a-f]{16}$/'],
            'level' => ['nullable', Rule::in(['all', 'errors', 'warnings', 'info'])],
            'q' => ['nullable', 'string', 'max:200'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ]);
        $filters = ['source' => $input['source'] ?? null, 'level' => $input['level'] ?? 'errors', 'q' => (string) ($input['q'] ?? ''), 'page' => (int) ($input['page'] ?? 1)];
        // With a search (e.g. a job's run id), every level is shown unless one was picked.
        if (! isset($input['level']) && $filters['q'] !== '') {
            $filters['level'] = 'all';
        }
        $data = $logs->read($filters['source'], $filters['level'], $filters['q'], $filters['page']);
        if ($request->wantsJson()) {
            return response()->json([...$data, 'filters' => $filters])->header('Cache-Control', 'private, no-store');
        }

        return Inertia::render('admin/error-logs', ['initial' => [...$data, 'filters' => $filters], 'endpoint' => route('admin.logs.index', absolute: false)]);
    }
}
