<?php

namespace App\Http\Controllers;

use App\Models\CloudAccount;
use App\Services\CostExportService;
use Illuminate\Http\Request;

class CostDashboardController extends Controller
{
    public function index(Request $request, CostExportService $costService)
    {
        abort_unless($request->user()->hasAnyPermission(['*', 'costs.view']), 403);

        $accounts = CloudAccount::where('provider', 'azure')->where('enabled', true)->get();
        $selectedAccountId = (int) ($request->query('account') ?: $accounts->first()?->id);

        $from = $request->query('from', now()->subDays(30)->format('Y-m-d'));
        $to = $request->query('to', now()->format('Y-m-d'));

        $byService = [];
        $dailyTotals = [];
        $totalCost = 0.0;

        if ($selectedAccountId) {
            $byService = $costService->summary($selectedAccountId, $from, $to);
            $dailyTotals = $costService->dailyTotals($selectedAccountId, $from, $to);
            $totalCost = collect($byService)->sum('total_cost');
        }

        return view('costs.index', compact(
            'accounts', 'selectedAccountId', 'from', 'to',
            'byService', 'dailyTotals', 'totalCost'
        ));
    }

    /**
     * Trigger an on-demand import.
     */
    public function import(Request $request, CostExportService $costService)
    {
        abort_unless($request->user()->hasAnyPermission(['*', 'costs.import']), 403);

        $accountId = (int) $request->input('account');
        $days = (int) $request->input('days', 30);

        $account = CloudAccount::findOrFail($accountId);
        $result = $costService->import($account, $days);

        if ($result['error']) {
            return back()->with('error', "Import failed: {$result['error']}");
        }

        return back()->with('success',
            "Imported {$result['imported']} line items. Total: \${$result['total_cost']} {$result['currency']}.");
    }
}
