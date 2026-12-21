<?php

namespace App\Http\Controllers;

use App\Models\CloudAccount;
use App\Models\VirtualMachine;
use App\Services\CloudWorker;
use App\Services\VirtualMachineInventorySynchronizer;
use Illuminate\Http\Request;

class DiscoveryController extends Controller
{
    public function index()
    {
        $accounts = CloudAccount::whereIn('provider', ['azure', 'aws', 'gcp'])
            ->where('enabled', true)
            ->withCount(['virtualMachines'])
            ->orderBy('name')
            ->get();

        $importedCount = VirtualMachine::where('origin', 'imported')->count();

        return view('discovery.index', [
            'accounts' => $accounts,
            'importedCount' => $importedCount,
        ]);
    }

    public function discover(Request $request, CloudWorker $worker)
    {
        $account = CloudAccount::findOrFail($request->input('cloud_account_id'));
        $this->authorize('view', $account);

        try {
            $result = $worker->discover($account);
            $account->update([
                'last_discovered_at' => now(),
                'discovered_resource_count' => $result['total_discovered'] ?? 0,
            ]);
        } catch (\Throwable $e) {
            return back()->with('error', "Discovery failed: {$e->getMessage()}");
        }

        $count = $result['total_discovered'] ?? 0;
        $rgs = $result['resource_groups_scanned'] ?? 0;

        return back()->with('success', "Discovered {$count} resources across {$rgs} resource groups.");
    }

    public function import(Request $request, VirtualMachineInventorySynchronizer $synchronizer)
    {
        $account = CloudAccount::findOrFail($request->input('cloud_account_id'));
        $this->authorize('view', $account);

        $defaultGroup = $account->groups()->first();
        if (! $defaultGroup) {
            return back()->with('error', "Cloud account '{$account->name}' has no VM group. Create a VM group before importing discovered resources.");
        }

        try {
            $summary = $synchronizer->sync($account, auth()->id());
        } catch (\Throwable $e) {
            return back()->with('error', "Discovery failed: {$e->getMessage()}");
        }

        return back()->with('success', "Import complete: {$summary['imported']} new resources imported, {$summary['updated']} existing resources updated, {$summary['removed']} missing resources marked removed.");
    }
}
