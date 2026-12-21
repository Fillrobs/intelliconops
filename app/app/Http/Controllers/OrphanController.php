<?php

namespace App\Http\Controllers;

use App\Models\OrphanedResource;
use App\Services\OrphanService;
use Illuminate\Http\Request;

class OrphanController extends Controller
{
    public function index(Request $request, OrphanService $orphanService)
    {
        $query = OrphanedResource::with('cloudAccount')
            ->when($request->filled('show'), function ($q) use ($request) {
                if ($request->input('show') === 'cleaned') {
                    return $q->cleaned();
                }

                return $q->uncleaned();
            }, fn ($q) => $q->uncleaned())
            ->when($request->filled('type'), fn ($q) => $q->where('resource_type', $request->input('type')))
            ->orderBy('resource_type')
            ->orderBy('name');

        $orphans = $query->paginate(25)->withQueryString();

        $stats = [
            'total' => OrphanedResource::uncleaned()->count(),
            'disks' => OrphanedResource::uncleaned()->where('resource_type', 'managed_disk')->count(),
            'nics' => OrphanedResource::uncleaned()->where('resource_type', 'network_interface')->count(),
            'pips' => OrphanedResource::uncleaned()->where('resource_type', 'public_ip_address')->count(),
            'cleaned' => OrphanedResource::cleaned()->count(),
        ];

        $monthlyWaste = $orphanService->totalMonthlyWaste();

        return view('orphans.index', compact('orphans', 'stats', 'monthlyWaste'));
    }

    public function detect(OrphanService $orphanService)
    {
        try {
            $result = $orphanService->detectAll();
            $count = $result['totalOrphaned'] ?? 0;

            if ($count > 0) {
                return back()->with('warning', "{$count} orphaned resources detected. Estimated monthly waste: \$".number_format($orphanService->totalMonthlyWaste(), 2));
            }

            return back()->with('success', 'No orphaned resources found.');
        } catch (\Throwable $e) {
            return back()->with('error', "Orphan detection failed: {$e->getMessage()}");
        }
    }

    public function cleanup(Request $request, OrphanedResource $orphan, OrphanService $orphanService)
    {
        $result = $orphanService->cleanup($orphan, $request->user()->id);

        if ($result['ok']) {
            return back()->with('success', "{$orphan->type_label} '{$orphan->name}' has been cleaned up.");
        }

        return back()->with('error', $result['error'] ?? 'Cleanup failed.');
    }

    public function cleanupAll(Request $request, OrphanService $orphanService)
    {
        $type = $request->input('type');
        $query = OrphanedResource::uncleaned();
        if ($type) {
            $query->where('resource_type', $type);
        }

        $count = $query->count();
        if ($count === 0) {
            return back()->with('info', 'No uncleaned orphaned resources to clean up.');
        }

        $cleaned = 0;
        $failed = 0;
        $errors = [];

        foreach ($query->cursor() as $orphan) {
            $result = $orphanService->cleanup($orphan, $request->user()->id);
            if ($result['ok']) {
                $cleaned++;
            } else {
                $failed++;
                $errors[] = "{$orphan->name}: ".($result['error'] ?? 'Unknown error');
            }
        }

        if ($failed > 0) {
            return back()->with('warning', "Cleaned {$cleaned} resources, {$failed} failed. ".implode('; ', $errors));
        }

        return back()->with('success', "All {$cleaned} orphaned resources have been cleaned up.");
    }
}
