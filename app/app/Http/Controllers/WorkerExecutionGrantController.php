<?php

namespace App\Http\Controllers;

use App\Services\WorkerExecutionGrantService;
use Illuminate\Http\Request;

class WorkerExecutionGrantController extends Controller
{
    public function consume(Request $request, WorkerExecutionGrantService $grants)
    {
        $workerToken = (string) config('services.intelliconops_worker.token');
        abort_unless($workerToken !== '' && hash_equals($workerToken, (string) $request->bearerToken()), 401);
        $grant = $grants->consume((string) $request->header(WorkerExecutionGrantService::HEADER));

        return response()->json(['grant_id' => $grant->id, 'consumed' => true]);
    }
}
