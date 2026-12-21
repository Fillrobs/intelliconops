<?php

use App\Http\Controllers\BlueprintController;
use App\Http\Controllers\CostDashboardController;
use App\Http\Controllers\DiscoveryController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\IacDeploymentController;
use App\Http\Controllers\OrphanController;
use App\Http\Controllers\ProvisioningJobController;
use App\Http\Controllers\SubnetController;
use App\Http\Controllers\VirtualMachineController;
use App\Http\Controllers\VmActionController;
use App\Http\Controllers\VmGroupController;
use App\Http\Controllers\VmSizeController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes — stateless, authenticated via Bearer token
|--------------------------------------------------------------------------
|
| These routes are authenticated by the 'api_token' middleware which reads
| the Authorization: Bearer <token> header.  Controllers can inspect the
| scoped permissions via request()->attributes->get('api_token').
|
*/

Route::middleware('api_token')->group(function () {

    // ── Virtual machines ───────────────────────────────────────────────
    Route::get('/virtual-machines', [VirtualMachineController::class, 'index']);
    Route::get('/virtual-machines/{virtualMachine}', [VirtualMachineController::class, 'show']);
    Route::post('/virtual-machines/{virtualMachine}/actions', VmActionController::class);
    Route::post('/virtual-machines/{virtualMachine}/detect-drift', [VirtualMachineController::class, 'detectDrift']);

    // ── Groups ──────────────────────────────────────────────────────────
    Route::get('/groups', [VmGroupController::class, 'index']);
    Route::get('/groups/{group}', [VmGroupController::class, 'show']);
    Route::get('/groups/{group}/vm-sizes', VmSizeController::class);
    Route::get('/groups/{group}/subnets', SubnetController::class);

    // ── Jobs ────────────────────────────────────────────────────────────
    Route::get('/jobs', [ProvisioningJobController::class, 'index']);
    Route::get('/jobs/{job}', [ProvisioningJobController::class, 'show']);

    // ── Blueprints ──────────────────────────────────────────────────────
    Route::get('/blueprints', [BlueprintController::class, 'index']);
    Route::get('/blueprints/{blueprint}', [BlueprintController::class, 'show']);

    // ── Discovery ───────────────────────────────────────────────────────
    Route::get('/discovery', [DiscoveryController::class, 'index']);

    // ── Orphans ─────────────────────────────────────────────────────────
    Route::get('/orphans', [OrphanController::class, 'index']);

    // ── Costs ───────────────────────────────────────────────────────────
    Route::get('/costs', [CostDashboardController::class, 'index']);

    // ── Health ──────────────────────────────────────────────────────────
    Route::get('/health', [HealthController::class, 'json']);

    // ── OpenTofu deployments ──────────────────────────────────────────
    Route::post('/iac/deployments', [IacDeploymentController::class, 'store']);
    Route::get('/iac/deployments/{deployment}', [IacDeploymentController::class, 'show']);
    Route::get('/iac/deployments/{deployment}/runs', [IacDeploymentController::class, 'runs']);
    Route::post('/iac/deployments/{deployment}/validate', [IacDeploymentController::class, 'validateDeployment']);
    Route::post('/iac/deployments/{deployment}/plan', [IacDeploymentController::class, 'plan']);
    Route::post('/iac/deployments/{deployment}/drift', [IacDeploymentController::class, 'detectDrift']);
    Route::post('/iac/deployments/{deployment}/destroy-plan', [IacDeploymentController::class, 'destroyPlan']);
    Route::post('/iac/plans/{plan}/approve', [IacDeploymentController::class, 'approve']);
    Route::post('/iac/plans/{plan}/reject', [IacDeploymentController::class, 'reject']);
    Route::post('/iac/destroy-plans/{plan}/approve', [IacDeploymentController::class, 'approveDestroy']);

    // ── OpenAPI spec (public, no auth) ──────────────────────────────────
});

// OpenAPI spec — publicly accessible
Route::get('/openapi.json', function () {
    $spec = file_get_contents(resource_path('openapi/openapi.json'));

    return response($spec, 200)->header('Content-Type', 'application/json');
});
