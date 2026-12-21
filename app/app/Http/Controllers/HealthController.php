<?php

namespace App\Http\Controllers;

use App\Services\HealthService;

class HealthController extends Controller
{
    public function index(HealthService $health)
    {
        $metrics = $health->gather();

        return view('health.index', [
            'metrics' => $metrics,
            'autoRefresh' => true,
        ]);
    }

    public function json(HealthService $health)
    {
        return response()->json($health->gather());
    }
}
