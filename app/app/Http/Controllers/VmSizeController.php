<?php

namespace App\Http\Controllers;

use App\Models\VmGroup;
use App\Services\VmSizeCatalog;
use Illuminate\Http\Request;

class VmSizeController extends Controller
{
    public function __invoke(Request $request, VmGroup $group, VmSizeCatalog $catalog)
    {
        $group->load(['members', 'cloudAccount']);
        $this->authorize('view', $group);
        $data = $request->validate([
            'zone' => ['nullable', 'string', 'max:20', 'regex:/^[a-zA-Z0-9-]+$/'],
        ]);

        return response()->json([
            'provider' => $group->cloudAccount->provider,
            'location' => $group->region,
            'zone' => $data['zone'] ?? null,
            'cached_for_seconds' => 3600,
            'sizes' => $catalog->forAccount($group->cloudAccount, $group->region, $data['zone'] ?? null),
        ]);
    }
}
