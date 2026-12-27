<?php

use App\Http\Controllers\AiDay2ArtifactController;
use App\Http\Controllers\AiDay2Controller;
use App\Http\Controllers\ApiTokenController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\AutomationCompositionController;
use App\Http\Controllers\AutomationKnowledgeController;
use App\Http\Controllers\AutomationWorkflowController;
use App\Http\Controllers\BlueprintCatalogueController;
use App\Http\Controllers\BlueprintChangeReviewController;
use App\Http\Controllers\BlueprintController;
use App\Http\Controllers\BlueprintMaintenanceController;
use App\Http\Controllers\BlueprintStudioController;
use App\Http\Controllers\BuildPreflightController;
use App\Http\Controllers\CloudAccountController;
use App\Http\Controllers\CloudTargetController;
use App\Http\Controllers\CostDashboardController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DiscoveryController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\KnowledgeEvaluationController;
use App\Http\Controllers\KnowledgeOntologyController;
use App\Http\Controllers\KnowledgeRetrievalController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OidcController;
use App\Http\Controllers\OpenTofuController;
use App\Http\Controllers\OrphanController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\PermissionAuditController;
use App\Http\Controllers\PermissionElevationController;
use App\Http\Controllers\ProvisioningJobController;
use App\Http\Controllers\RbacGroupController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\SearchContextController;
use App\Http\Controllers\SubnetController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VirtualMachineController;
use App\Http\Controllers\VmActionController;
use App\Http\Controllers\VmConsoleController;
use App\Http\Controllers\VmGroupController;
use App\Http\Controllers\VmSizeController;
use App\Http\Controllers\WebhookController;
use App\Http\Controllers\WorkflowSecretController;
use Illuminate\Support\Facades\Route;

// Unauthenticated release/readiness endpoint. Reports only non-sensitive
// status: liveness, environment, and the RELEASE_SHA injected at build time.
Route::get('/release', function () {
    return response()->json([
        'status' => 'up',
        'environment' => config('app.env'),
        'release_sha' => (string) config('app.release_sha'),
    ]);
})->name('release');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'create'])->name('login');
    Route::post('/login', [AuthController::class, 'store'])->middleware('throttle:10,1')->name('login.store');
    Route::get('/auth/oidc/redirect', [OidcController::class, 'redirect'])->name('oidc.redirect');
    Route::get('/auth/oidc/callback', [OidcController::class, 'callback'])->name('oidc.callback');
    Route::get('/password/reset/{token}', [PasswordResetController::class, 'edit'])->name('password.reset');
    Route::post('/password/reset', [PasswordResetController::class, 'update'])->middleware('throttle:10,1')->name('password.update');
});

Route::middleware(['auth', 'active'])->group(function () {
    Route::get('/', DashboardController::class)->name('dashboard');
    Route::post('/logout', [AuthController::class, 'destroy'])->name('logout');

    Route::get('/virtual-machines/{provider}/create', [VirtualMachineController::class, 'createByProvider'])
        ->where('provider', 'aws|azure|gcp|mock')
        ->name('virtual-machines.create.by-provider');
    Route::post('/virtual-machines/resync', [VirtualMachineController::class, 'resync'])
        ->middleware('throttle:5,1')
        ->name('virtual-machines.resync');
    Route::resource('virtual-machines', VirtualMachineController::class)
        ->parameters(['virtual-machines' => 'virtualMachine'])
        ->only(['index', 'create', 'store', 'show', 'destroy']);
    Route::post('/virtual-machines/hyperv', [VirtualMachineController::class, 'storeHyperV'])->name('virtual-machines.store-hyperv');
    Route::post('/virtual-machines/{virtualMachine}/refresh-cost', [VirtualMachineController::class, 'refreshCost'])->name('virtual-machines.refresh-cost');
    Route::post('/virtual-machines/{virtualMachine}/actions', VmActionController::class)->name('virtual-machines.actions');
    Route::post('/virtual-machines/{virtualMachine}/detect-drift', [VirtualMachineController::class, 'detectDrift'])->name('virtual-machines.detect-drift');
    Route::get('/virtual-machines/{virtualMachine}/web-preview/{path?}', [VirtualMachineController::class, 'webPreview'])
        ->where('path', '.*')
        ->name('virtual-machines.web-preview');

    // AI Day-2 Operations
    Route::get('/virtual-machines/{virtualMachine}/ansible-studio', [AiDay2Controller::class, 'studio'])->name('virtual-machines.ansible-studio');
    Route::post('/virtual-machines/{virtualMachine}/ansible-studio/preview', [AiDay2Controller::class, 'preview'])->name('virtual-machines.ansible-studio.preview');
    Route::post('/virtual-machines/{virtualMachine}/ansible-studio/revisions', [AiDay2Controller::class, 'saveRevision'])->name('virtual-machines.ansible-studio.revisions.store');
    Route::prefix('virtual-machines/{virtualMachine}/ai-day2')->name('virtual-machines.ai-day2.')->group(function () {
        Route::get('/configuration', [AiDay2Controller::class, 'configuration'])->name('configuration');
        Route::get('/operations', [AiDay2Controller::class, 'operations'])->name('operations');
        Route::post('/generate', [AiDay2Controller::class, 'generate'])->name('generate');
    });
    Route::prefix('ai-day2/operations/{operation}')->name('ai-day2.')->group(function () {
        Route::get('/', [AiDay2Controller::class, 'show'])->name('show');
        Route::post('/approve', [AiDay2Controller::class, 'approve'])->name('approve');
        Route::post('/validate', [AiDay2Controller::class, 'validateRevision'])->name('validate');
        Route::post('/execute', [AiDay2Controller::class, 'execute'])->name('execute');
        Route::post('/cancel', [AiDay2Controller::class, 'cancel'])->name('cancel');
        Route::post('/re-execute', [AiDay2Controller::class, 'reExecute'])->name('re-execute');
        Route::post('/generate-remediation', [AiDay2Controller::class, 'generateRemediation'])->name('generate-remediation');
        Route::post('/rollback', [AiDay2Controller::class, 'createRollback'])->name('rollback');
        Route::post('/save-template', [AiDay2Controller::class, 'saveTemplate'])->name('save-template');
        Route::post('/save-action', [AiDay2Controller::class, 'saveTemplate'])->name('save-action');
        Route::post('/save-blueprint', [AiDay2Controller::class, 'saveBlueprint'])->name('save-blueprint');
    });
    Route::get('/ai-day2/templates', [AiDay2Controller::class, 'templates'])->name('ai-day2.templates');
    Route::get('/ai-day2/artifacts/{artifact}', [AiDay2ArtifactController::class, 'show'])->name('ai-day2.artifacts.show');
    Route::get('/ai-day2/artifacts/{artifact}/download', [AiDay2ArtifactController::class, 'download'])->name('ai-day2.artifacts.download');
    Route::delete('/ai-day2/templates/{operation}', [AiDay2Controller::class, 'deleteTemplate'])->name('ai-day2.delete-template');
    Route::post('/virtual-machines/{virtualMachine}/ai-day2/apply-template', [AiDay2Controller::class, 'applyTemplate'])->name('virtual-machines.ai-day2.apply-template');
    Route::post('/virtual-machines/{virtualMachine}/extend-lease', [VirtualMachineController::class, 'extendLease'])->name('virtual-machines.extend-lease');
    Route::post('/virtual-machines/{virtualMachine}/schedules', [VirtualMachineController::class, 'storeSchedule'])->name('virtual-machines.schedules.store');
    Route::post('/virtual-machines/{virtualMachine}/schedules/{schedule}/toggle', [VirtualMachineController::class, 'toggleSchedule'])->name('virtual-machines.schedules.toggle');
    Route::delete('/virtual-machines/{virtualMachine}/schedules/{schedule}', [VirtualMachineController::class, 'destroySchedule'])->name('virtual-machines.schedules.destroy');

    Route::resource('groups', VmGroupController::class)->only(['index', 'create', 'store', 'show', 'edit', 'update']);
    Route::post('/groups/{group}/members', [VmGroupController::class, 'addMember'])->name('groups.members.store');
    Route::get('/groups/{group}/vm-sizes', VmSizeController::class)->name('groups.vm-sizes');
    Route::get('/groups/{group}/subnets', SubnetController::class)->name('groups.subnets');
    Route::post('/groups/{group}/preflight', BuildPreflightController::class)->name('groups.preflight');
    Route::post('/groups/{group}/cost-estimate', [VirtualMachineController::class, 'costEstimate'])->name('groups.cost-estimate');

    Route::get('/jobs', [ProvisioningJobController::class, 'index'])->name('jobs.index');
    Route::get('/jobs/{job}', [ProvisioningJobController::class, 'show'])->name('jobs.show');

    Route::get('/catalogue', [BlueprintCatalogueController::class, 'index'])->name('catalogue.index');
    Route::get('/catalogue/admin', [BlueprintCatalogueController::class, 'admin'])->name('catalogue.admin');
    Route::put('/catalogue/admin/{blueprint}', [BlueprintCatalogueController::class, 'update'])->name('catalogue.admin.update');

    Route::get('/workflows', [AutomationWorkflowController::class, 'index'])->name('workflows.index');
    Route::get('/workflows/compose', [AutomationCompositionController::class, 'compose'])->name('workflows.compose');
    Route::post('/workflows/compose/plan', [AutomationCompositionController::class, 'plan'])->middleware('throttle:10,1')->name('workflows.compose.plan');
    Route::get('/workflows/compose/plans/{plan}', [AutomationCompositionController::class, 'show'])->name('workflows.compose.plans.show');
    Route::post('/workflows/compose/plans/{plan}/approve', [AutomationCompositionController::class, 'approve'])->name('workflows.compose.plans.approve');
    Route::post('/workflows/compose/plans/{plan}/build', [AutomationCompositionController::class, 'build'])->name('workflows.compose.plans.build');
    Route::post('/workflows/compose/plans/{plan}/steps/{step}/review-publish', [AutomationCompositionController::class, 'reviewPublish'])->name('workflows.compose.plans.steps.review-publish');
    Route::get('/workflows/compose/plans/{plan}/status', [AutomationCompositionController::class, 'status'])->name('workflows.compose.plans.status');
    Route::get('/workflows/compose/plans/{plan}/progress', [AutomationCompositionController::class, 'progress'])->name('workflows.compose.plans.progress');
    Route::post('/workflows/compose/plans/{plan}/cancel', [AutomationCompositionController::class, 'cancel'])->name('workflows.compose.plans.cancel');
    Route::get('/workflows/{workflow}', [AutomationWorkflowController::class, 'show'])->name('workflows.show');
    Route::post('/workflows/{workflow}/runs', [AutomationWorkflowController::class, 'store'])->name('workflows.runs.store');
    Route::get('/workflow-runs/{run}', [AutomationWorkflowController::class, 'run'])->name('workflows.runs.show');
    Route::get('/workflow-runs/{run}/status', [AutomationWorkflowController::class, 'status'])->name('workflows.runs.status');
    Route::post('/workflow-runs/{run}/steps/{stepRun}/approve', [AutomationWorkflowController::class, 'approve'])->name('workflows.runs.steps.approve');
    Route::post('/workflow-runs/{run}/steps/{stepRun}/reject', [AutomationWorkflowController::class, 'reject'])->name('workflows.runs.steps.reject');
    Route::post('/workflow-runs/{run}/steps/{stepRun}/retry', [AutomationWorkflowController::class, 'retry'])->name('workflows.runs.steps.retry');
    Route::post('/workflow-runs/{run}/cancel', [AutomationWorkflowController::class, 'cancel'])->name('workflows.runs.cancel');

    Route::get('/blueprints', [BlueprintController::class, 'index'])->name('blueprints.index');
    Route::get('/blueprint-adoption', [BlueprintChangeReviewController::class, 'adoption'])->name('blueprints.adoption.index');
    Route::post('/blueprint-adoption/{version}', [BlueprintChangeReviewController::class, 'submitAdoption'])->name('blueprints.adoption.submit');
    Route::get('/blueprint-reviews', [BlueprintChangeReviewController::class, 'index'])->name('blueprints.reviews.index');
    Route::get('/blueprint-reviews/{review}', [BlueprintChangeReviewController::class, 'show'])->name('blueprints.reviews.show');
    Route::get('/blueprint-reviews/{review}/module-source', [BlueprintChangeReviewController::class, 'moduleSource'])->middleware('throttle:30,1')->name('blueprints.reviews.module-source');
    Route::post('/blueprint-reviews/{review}/{decision}', [BlueprintChangeReviewController::class, 'decide'])->whereIn('decision', ['approved', 'declined', 'withdrawn'])->name('blueprints.reviews.decide');
    Route::post('/blueprints/{blueprint}/reviews', [BlueprintChangeReviewController::class, 'store'])->name('blueprints.reviews.store');
    Route::post('/blueprints/{blueprint}/versions/{version}/revoke', [BlueprintChangeReviewController::class, 'revoke'])->name('blueprints.versions.revoke');
    Route::get('/blueprints/create', [BlueprintController::class, 'create'])->name('blueprints.create');
    Route::post('/blueprints', [BlueprintController::class, 'store'])->name('blueprints.store');
    Route::post('/blueprints/ai-draft', [BlueprintController::class, 'generateBlueprintDraft'])->middleware('throttle:10,1')->name('blueprints.ai-draft');
    Route::get('/blueprints/{blueprint}/studio', [BlueprintStudioController::class, 'show'])->name('blueprints.studio');
    Route::get('/blueprints/{blueprint}/studio/module-source', [BlueprintStudioController::class, 'moduleSource'])->middleware('throttle:30,1')->name('blueprints.studio.module-source');
    Route::put('/blueprints/{blueprint}/studio', [BlueprintStudioController::class, 'update'])->name('blueprints.studio.update');
    Route::post('/blueprints/{blueprint}/studio/validate', [BlueprintStudioController::class, 'validateDraft'])->middleware('throttle:10,1')->name('blueprints.studio.validate');
    Route::post('/blueprints/{blueprint}/studio/ai-proposal', [BlueprintStudioController::class, 'aiProposal'])->middleware('throttle:10,1')->name('blueprints.studio.ai-proposal');
    Route::get('/blueprints/{blueprint}/versions/{version}/source', [BlueprintStudioController::class, 'versionSource'])->name('blueprints.versions.source');
    Route::get('/blueprints/{blueprint}/versions/{version}/module-source', [BlueprintStudioController::class, 'versionModuleSource'])->middleware('throttle:30,1')->name('blueprints.versions.module-source');
    Route::get('/blueprints/{blueprint}', [BlueprintController::class, 'show'])->name('blueprints.show');
    Route::put('/blueprints/{blueprint}', [BlueprintController::class, 'update'])->name('blueprints.update');
    Route::post('/blueprints/{blueprint}/publish', [BlueprintController::class, 'publish'])->name('blueprints.publish');
    Route::post('/blueprints/{blueprint}/deprecate', [BlueprintController::class, 'deprecate'])->name('blueprints.deprecate');
    Route::post('/blueprints/{blueprint}/retire', [BlueprintController::class, 'retire'])->name('blueprints.retire');
    Route::post('/blueprints/{blueprint}/draft', [BlueprintController::class, 'createDraft'])->name('blueprints.draft');
    Route::put('/blueprints/{blueprint}/workflow', [BlueprintController::class, 'updateWorkflow'])->name('blueprints.workflow.update');
    Route::post('/blueprints/{blueprint}/workflow/validate', [BlueprintController::class, 'validateWorkflow'])->middleware('throttle:10,1')->name('blueprints.workflow.validate');
    Route::post('/blueprints/{blueprint}/workflow/draft', [BlueprintController::class, 'draftWorkflow'])->middleware('throttle:10,1')->name('blueprints.workflow.draft');

    Route::middleware('permission:iac.view,iac.plan')->group(function () {
        Route::get('/opentofu', [OpenTofuController::class, 'index'])->name('opentofu.index');
        Route::get('/opentofu/{deployment}', [OpenTofuController::class, 'show'])->name('opentofu.show');
    });
    Route::middleware('permission:iac.plan')->group(function () {
        Route::get('/opentofu/cloud-accounts/{account}/subnets', [OpenTofuController::class, 'subnets'])
            ->middleware('throttle:20,1')
            ->name('opentofu.cloud-accounts.subnets');
        Route::get('/opentofu/cloud-accounts/{account}/security-groups', [OpenTofuController::class, 'securityGroups'])
            ->middleware('throttle:20,1')
            ->name('opentofu.cloud-accounts.security-groups');
        Route::get('/opentofu/cloud-accounts/{account}/machine-types', [OpenTofuController::class, 'machineTypes'])
            ->middleware('throttle:20,1')
            ->name('opentofu.cloud-accounts.machine-types');
        Route::post('/opentofu', [OpenTofuController::class, 'store'])->name('opentofu.store');
        Route::post('/opentofu/{deployment}/validate', [OpenTofuController::class, 'validateDeployment'])
            ->middleware('throttle:5,1')
            ->name('opentofu.validate');
        Route::post('/opentofu/{deployment}/plan', [OpenTofuController::class, 'planDeployment'])
            ->middleware('throttle:3,1')
            ->name('opentofu.plan');
        Route::post('/opentofu/{deployment}/drift', [OpenTofuController::class, 'detectDrift'])
            ->middleware('throttle:3,1')
            ->name('opentofu.drift');
        Route::post('/opentofu/{deployment}/replan', [OpenTofuController::class, 'updateAndReplan'])
            ->middleware('throttle:3,1')
            ->name('opentofu.replan');
        Route::post('/opentofu/{deployment}/plans/{plan}/reject', [OpenTofuController::class, 'rejectPlan'])
            ->name('opentofu.plans.reject');
    });
    Route::middleware('permission:iac.apply')->group(function () {
        Route::post('/opentofu/{deployment}/plans/{plan}/approve', [OpenTofuController::class, 'approvePlan'])
            ->middleware('throttle:3,1')
            ->name('opentofu.plans.approve');
    });
    Route::middleware('permission:iac.destroy')->group(function () {
        Route::post('/opentofu/{deployment}/destroy-plan', [OpenTofuController::class, 'destroyPlan'])
            ->middleware('throttle:5,1')
            ->name('opentofu.destroy-plan');
        Route::post('/opentofu/{deployment}/destroy-plans/{plan}/approve', [OpenTofuController::class, 'approveDestroy'])
            ->middleware('throttle:5,1')
            ->name('opentofu.destroy-plans.approve');
    });

    Route::get('/discovery', [DiscoveryController::class, 'index'])->name('discovery.index');
    Route::post('/discovery/discover', [DiscoveryController::class, 'discover'])->name('discovery.discover');
    Route::post('/discovery/import', [DiscoveryController::class, 'import'])->name('discovery.import');

    Route::get('/orphans', [OrphanController::class, 'index'])->name('orphans.index');
    Route::post('/orphans/detect', [OrphanController::class, 'detect'])->name('orphans.detect');
    Route::post('/orphans/{orphan}/cleanup', [OrphanController::class, 'cleanup'])->name('orphans.cleanup');
    Route::post('/orphans/cleanup-all', [OrphanController::class, 'cleanupAll'])->name('orphans.cleanup-all');

    Route::post('/jobs/{job}/approve', [ProvisioningJobController::class, 'approve'])->name('jobs.approve');
    Route::post('/jobs/{job}/execution/{decision}', [ProvisioningJobController::class, 'executionDecision'])->whereIn('decision', ['released', 'declined'])->name('jobs.execution.decision');
    Route::post('/jobs/{job}/reject', [ProvisioningJobController::class, 'reject'])->name('jobs.reject');
    Route::put('/jobs/{job}/parameters', [ProvisioningJobController::class, 'updateParameters'])->name('jobs.parameters.update');
    Route::post('/jobs/{job}/retry', [ProvisioningJobController::class, 'retry'])->name('jobs.retry');
    Route::post('/jobs/{job}/resume', [ProvisioningJobController::class, 'resume'])->name('jobs.resume');
    Route::post('/jobs/{job}/cancel', [ProvisioningJobController::class, 'cancel'])->name('jobs.cancel');
    Route::post('/jobs/{job}/reconcile', [ProvisioningJobController::class, 'reconcile'])->name('jobs.reconcile');
    Route::post('/jobs/{job}/compensate', [ProvisioningJobController::class, 'compensate'])->name('jobs.compensate');
    Route::get('/jobs/{job}/source', [BlueprintStudioController::class, 'jobSource'])->name('jobs.source');
    Route::get('/jobs/{job}/evidence', [ProvisioningJobController::class, 'evidence'])->name('jobs.evidence');
    Route::get('/jobs/{job}/evidence/export', [ProvisioningJobController::class, 'evidence'])->name('jobs.evidence.export');

    Route::middleware('permission:cloud_accounts.view_any')->group(function () {
        // ── Cloud Targets (multi-provider infrastructure abstraction) ──────────
        Route::resource('cloud-targets', CloudTargetController::class);
        Route::post('/cloud-targets/{cloudTarget}/test', [CloudTargetController::class, 'test'])->name('cloud-targets.test');
        Route::post('/cloud-targets/{cloudTarget}/sync', [CloudTargetController::class, 'sync'])->name('cloud-targets.sync');
        Route::get('/cloud-targets/{cloudTarget}/vms/create', [CloudTargetController::class, 'vmForm'])->name('cloud-targets.vms.create');
        Route::post('/cloud-targets/{cloudTarget}/vms', [CloudTargetController::class, 'createVm'])->name('cloud-targets.vms.store');
        Route::post('/cloud-targets/{cloudTarget}/vms/{resourceId}/{action}', [CloudTargetController::class, 'vmAction'])
            ->where('action', 'start|stop|restart')
            ->name('cloud-targets.vms.action');
        Route::delete('/cloud-targets/{cloudTarget}/vms/{resourceId}', [CloudTargetController::class, 'deleteVm'])->name('cloud-targets.vms.destroy');

        Route::resource('cloud-accounts', CloudAccountController::class)->only(['index', 'create', 'store', 'edit', 'update']);

        // Verify cloud account credentials
        Route::post('/cloud-accounts/{cloudAccount}/verify', [CloudAccountController::class, 'verify'])->name('cloud-accounts.verify');

        // Connectivity configuration (provider-aware routes)
        Route::get('/cloud-accounts/{cloudAccount}/{provider}/connectivity', [CloudAccountController::class, 'connectivity'])
            ->where('provider', 'azure|aws|gcp')
            ->name('cloud-accounts.connectivity');
        Route::put('/cloud-accounts/{cloudAccount}/connectivity', [CloudAccountController::class, 'updateConnectivity'])->name('cloud-accounts.connectivity.update');
        Route::post('/cloud-accounts/{cloudAccount}/connectivity/provision', [CloudAccountController::class, 'provisionConnectivity'])->name('cloud-accounts.connectivity.provision');
        Route::post('/cloud-accounts/{cloudAccount}/connectivity/execute', [CloudAccountController::class, 'executeProvisionCommand'])->name('cloud-accounts.connectivity.execute');
        Route::post('/cloud-accounts/{cloudAccount}/connectivity/activate', [CloudAccountController::class, 'activateTunnel'])->name('cloud-accounts.connectivity.activate');
        Route::post('/cloud-accounts/{cloudAccount}/connectivity/recover', [CloudAccountController::class, 'recoverTunnel'])->name('cloud-accounts.connectivity.recover');
        Route::post('/cloud-accounts/{cloudAccount}/connectivity/automation-ssh-key', [CloudAccountController::class, 'provisionAutomationSshKey'])->name('cloud-accounts.connectivity.automation-ssh-key');
        Route::post('/cloud-accounts/{cloudAccount}/connectivity/teardown', [CloudAccountController::class, 'teardownConnectivity'])->name('cloud-accounts.connectivity.teardown');
        Route::get('/cloud-accounts/{cloudAccount}/connectivity/status', [CloudAccountController::class, 'connectivityStatus'])->name('cloud-accounts.connectivity.status');
        Route::post('/cloud-accounts/{cloudAccount}/connectivity/workload-nat', [CloudAccountController::class, 'toggleWorkloadNat'])->name('cloud-accounts.connectivity.workload-nat');
        Route::get('/cloud-accounts/{cloudAccount}/connectivity/workload-nat/status', [CloudAccountController::class, 'workloadNatStatus'])->name('cloud-accounts.connectivity.workload-nat.status');
        Route::post('/cloud-accounts/{cloudAccount}/repair-tunnel', [CloudAccountController::class, 'repairTunnel'])->name('cloud-accounts.repair-tunnel');

        Route::get('/health', [HealthController::class, 'index'])->name('health.index');
        Route::get('/health/json', [HealthController::class, 'json'])->name('health.json');
        Route::post('/virtual-machines/{virtualMachine}/console', VmConsoleController::class)
            ->middleware('throttle:6,1')
            ->name('virtual-machines.console');
        Route::post('/virtual-machines/{virtualMachine}/console/grant', [VmConsoleController::class, 'grant'])
            ->middleware('throttle:6,1')
            ->name('virtual-machines.console.grant');
        Route::get('/console/templates', [VmConsoleController::class, 'templates'])
            ->name('console.templates');
        Route::post('/virtual-machines/{virtualMachine}/maintenance/{action}', BlueprintMaintenanceController::class)
            ->where('action', '[a-z][a-z0-9_]{1,63}')
            ->name('virtual-machines.maintenance');
    });

    // Notifications (all authenticated users)
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllRead'])->name('notifications.mark-all-read');
    Route::post('/notifications/{notification}/mark-read', [NotificationController::class, 'markRead'])->name('notifications.mark-read');
    Route::get('/notifications/{notification}/go', [NotificationController::class, 'go'])->name('notifications.go');

    // Webhooks (admin only — enforced in controller)
    Route::resource('webhooks', WebhookController::class)->only(['index', 'create', 'store', 'show', 'destroy']);
    Route::post('/webhooks/{webhook}/toggle', [WebhookController::class, 'toggle'])->name('webhooks.toggle');
    Route::post('/webhooks/{webhook}/test', [WebhookController::class, 'test'])->name('webhooks.test');

    // Local retrieval mode override is restricted to local administrators.
    Route::get('/search-context', [SearchContextController::class, 'index'])->name('search-context.index');
    Route::post('/search-context', [SearchContextController::class, 'update'])
        ->middleware('throttle:10,1')
        ->name('search-context.update');

    // Cost dashboard (admin + costs.view permission)
    Route::get('/costs', [CostDashboardController::class, 'index'])->name('costs.index');
    Route::post('/costs/import', [CostDashboardController::class, 'import'])->name('costs.import');

    // API tokens
    Route::resource('api-tokens', ApiTokenController::class)->only(['index', 'store', 'destroy']);

    // Roles (admin only via controller)
    Route::resource('roles', RoleController::class)->only(['index', 'store', 'update', 'destroy']);

    // RBAC groups (admin only via controller)
    Route::resource('rbac-groups', RbacGroupController::class)->only(['index', 'store', 'update', 'destroy']);
    Route::post('/rbac-groups/{rbacGroup}/toggle', [RbacGroupController::class, 'toggle'])->name('rbac-groups.toggle');
    Route::get('/users/{user}/permissions-audit', [PermissionAuditController::class, 'show'])->name('users.permissions-audit');

    // Users (admin only via controller)
    Route::resource('users', UserController::class)->only(['index', 'store', 'show', 'update']);
    Route::post('/users/{user}/toggle', [UserController::class, 'toggle'])->name('users.toggle');
    Route::post('/users/{user}/password-reset', [UserController::class, 'sendPasswordReset'])->middleware('throttle:6,1')->name('users.password-reset');
    Route::post('/users/{user}/invitation-link', [UserController::class, 'createInvitationLink'])->middleware('throttle:6,1')->name('users.invitation-link');

    // Just-in-time permission elevations
    Route::get('/elevations', [PermissionElevationController::class, 'index'])->name('elevations.index');
    Route::post('/elevations', [PermissionElevationController::class, 'store'])->middleware('throttle:10,1')->name('elevations.store');
    Route::post('/elevations/{elevation}/approve', [PermissionElevationController::class, 'approve'])->name('elevations.approve');
    Route::post('/elevations/{elevation}/reject', [PermissionElevationController::class, 'reject'])->name('elevations.reject');
    Route::post('/elevations/{elevation}/revoke', [PermissionElevationController::class, 'revoke'])->name('elevations.revoke');

    // Approved retrieval context for blueprint authoring
    Route::get('/automation-knowledge', [AutomationKnowledgeController::class, 'index'])->name('automation-knowledge.index');
    Route::get('/automation-knowledge/retrievals', [KnowledgeRetrievalController::class, 'index'])->name('automation-knowledge.retrievals.index');
    Route::get('/automation-knowledge/retrievals/{event}', [KnowledgeRetrievalController::class, 'show'])->name('automation-knowledge.retrievals.show');
    Route::get('/automation-knowledge/evaluations', [KnowledgeEvaluationController::class, 'index'])->name('automation-knowledge.evaluations.index');
    Route::get('/automation-knowledge/evaluations/{run}', [KnowledgeEvaluationController::class, 'show'])->name('automation-knowledge.evaluations.show');
    Route::get('/automation-knowledge/evaluations/{run}/export', [KnowledgeEvaluationController::class, 'export'])->name('automation-knowledge.evaluations.export');
    Route::get('/automation-knowledge/review', [KnowledgeOntologyController::class, 'review'])->name('automation-knowledge.review');
    Route::get('/automation-knowledge/graph', [KnowledgeOntologyController::class, 'graph'])->name('automation-knowledge.graph');
    Route::get('/automation-knowledge/graph/data', [KnowledgeOntologyController::class, 'graphData'])->name('automation-knowledge.graph-data');
    Route::post('/automation-knowledge/concepts', [KnowledgeOntologyController::class, 'storeConcept'])->name('automation-knowledge.concepts.store');
    Route::post('/automation-knowledge/assertions', [KnowledgeOntologyController::class, 'storeAssertion'])->name('automation-knowledge.assertions.store');
    Route::post('/automation-knowledge/concepts/{concept}/approve', [KnowledgeOntologyController::class, 'approveConcept'])->name('automation-knowledge.concepts.approve');
    Route::post('/automation-knowledge/concepts/{concept}/reject', [KnowledgeOntologyController::class, 'rejectConcept'])->name('automation-knowledge.concepts.reject');
    Route::post('/automation-knowledge/assertions/{assertion}/approve', [KnowledgeOntologyController::class, 'approveAssertion'])->name('automation-knowledge.assertions.approve');
    Route::post('/automation-knowledge/assertions/{assertion}/reject', [KnowledgeOntologyController::class, 'rejectAssertion'])->name('automation-knowledge.assertions.reject');
    Route::post('/automation-knowledge/assertions/{assertion}/withdraw', [KnowledgeOntologyController::class, 'withdrawAssertion'])->name('automation-knowledge.assertions.withdraw');
    Route::post('/automation-knowledge', [AutomationKnowledgeController::class, 'store'])->name('automation-knowledge.store');
    Route::post('/automation-knowledge/{automationKnowledge}/toggle', [AutomationKnowledgeController::class, 'toggle'])->name('automation-knowledge.toggle');
    Route::post('/automation-knowledge/{automationKnowledge}/restore', [AutomationKnowledgeController::class, 'restore'])->name('automation-knowledge.restore');
    Route::delete('/automation-knowledge/{automationKnowledge}', [AutomationKnowledgeController::class, 'destroy'])->name('automation-knowledge.destroy');

    // Write-only encrypted workflow secrets
    Route::get('/workflow-secrets', [WorkflowSecretController::class, 'index'])->name('workflow-secrets.index');
    Route::post('/workflow-secrets', [WorkflowSecretController::class, 'store'])->name('workflow-secrets.store');
    Route::put('/workflow-secrets/{workflowSecret}/rotate', [WorkflowSecretController::class, 'rotate'])->name('workflow-secrets.rotate');
    Route::post('/workflow-secrets/{workflowSecret}/revoke', [WorkflowSecretController::class, 'revoke'])->name('workflow-secrets.revoke');

    // API documentation
    Route::get('/api/docs', fn () => view('api-docs'))->name('api.docs');
});
