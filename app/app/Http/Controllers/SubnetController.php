<?php

namespace App\Http\Controllers;

use App\Models\VmGroup;
use App\Services\CloudWorker;
use Illuminate\Http\JsonResponse;

class SubnetController extends Controller
{
    public function __invoke(VmGroup $group, CloudWorker $worker): JsonResponse
    {
        $account = $group->cloudAccount;

        try {
            $subnets = $worker->listSubnets($account, $group->region);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['error' => $e->getMessage()], 502);
        }

        return response()->json(['subnets' => $subnets]);
    }
}
