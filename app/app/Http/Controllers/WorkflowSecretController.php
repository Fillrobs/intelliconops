<?php

namespace App\Http\Controllers;

use App\Models\WorkflowSecret;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class WorkflowSecretController extends Controller
{
    public function index(Request $request)
    {
        abort_unless($request->user()->hasPermission('*'), 403);

        return view('workflow-secrets.index', [
            'secrets' => WorkflowSecret::with(['creator', 'rotator'])->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request)
    {
        abort_unless($request->user()->hasPermission('*'), 403);
        $request->merge(['name' => strtoupper((string) $request->input('name'))]);
        $data = $request->validate($this->rules(true));
        $secret = WorkflowSecret::create([
            ...$data,
            'name' => $data['name'],
            'active' => true,
            'created_by' => $request->user()->id,
            'rotated_by' => $request->user()->id,
            'rotated_at' => now(),
        ]);
        Audit::record('workflow_secret.created', $secret, null, $this->snapshot($secret));

        return back()->with('success', "Vault secret {$secret->name} created. Its value cannot be viewed again.");
    }

    public function rotate(Request $request, WorkflowSecret $workflowSecret)
    {
        abort_unless($request->user()->hasPermission('*'), 403);
        $data = $request->validate([
            'value' => ['required', 'string', 'min:12', 'max:50000'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);
        $before = $this->snapshot($workflowSecret);
        $workflowSecret->update([
            'value' => $data['value'],
            'expires_at' => $data['expires_at'] ?? $workflowSecret->expires_at,
            'version' => $workflowSecret->version + 1,
            'active' => true,
            'rotated_by' => $request->user()->id,
            'rotated_at' => now(),
            'revoked_by' => null,
            'revoked_at' => null,
        ]);
        Audit::record('workflow_secret.rotated', $workflowSecret, $before, $this->snapshot($workflowSecret->fresh()));

        return back()->with('success', "Vault secret {$workflowSecret->name} rotated to version {$workflowSecret->version}.");
    }

    public function revoke(Request $request, WorkflowSecret $workflowSecret)
    {
        abort_unless($request->user()->hasPermission('*'), 403);
        abort_unless($workflowSecret->active, 409, 'Secret is already revoked.');
        $before = $this->snapshot($workflowSecret);
        $workflowSecret->update([
            'active' => false,
            'revoked_by' => $request->user()->id,
            'revoked_at' => now(),
        ]);
        Audit::record('workflow_secret.revoked', $workflowSecret, $before, $this->snapshot($workflowSecret->fresh()));

        return back()->with('success', "Vault secret {$workflowSecret->name} revoked. Existing workflows can no longer resolve it.");
    }

    private function rules(bool $creating): array
    {
        return [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:128', 'regex:/^[A-Za-z][A-Za-z0-9_]{1,127}$/', Rule::unique('workflow_secrets', 'name')],
            'label' => ['required', 'string', 'max:160'],
            'type' => ['required', Rule::in(['password', 'api_token', 'ssh_private_key', 'certificate', 'generic'])],
            'purpose' => ['nullable', 'string', 'max:500'],
            'value' => ['required', 'string', 'min:12', 'max:50000'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ];
    }

    private function snapshot(WorkflowSecret $secret): array
    {
        return $secret->only(['id', 'name', 'label', 'type', 'purpose', 'version', 'active', 'expires_at', 'rotated_at', 'last_used_at', 'use_count', 'created_by', 'rotated_by', 'revoked_by', 'revoked_at']);
    }
}
