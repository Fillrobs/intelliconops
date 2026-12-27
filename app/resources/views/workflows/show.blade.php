@extends('layouts.app')
@section('title', $workflow->label)
@section('content')
@php
    $requiredInputs = $version->input_schema['required'] ?? [];
    $inputProperties = $version->input_schema['properties'] ?? [];
    $statusColour = fn (string $status) => match ($status) {
        'succeeded' => 'success',
        'failed', 'cancelled' => 'danger',
        'running' => 'primary',
        'waiting_approval', 'waiting_release', 'retry_wait' => 'warning',
        default => 'secondary',
    };
@endphp

<div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
    <div>
        <a href="{{ route('workflows.index') }}" class="small text-decoration-none"><i class="bi bi-arrow-left"></i> Workflows</a>
        <div class="eyebrow mt-2">PUBLISHED WORKFLOW</div>
        <h1 class="page-title mb-1">{{ $workflow->label }}</h1>
        <div class="d-flex flex-wrap gap-2">
            <span class="badge text-bg-success">Published</span>
            <span class="badge text-bg-info">{{ strtoupper($provider ?? 'mixed') }}</span>
            <span class="badge text-bg-light border">Version {{ $version->version }}</span>
            <span class="badge text-bg-light border">{{ $version->steps->count() }} Blueprints</span>
            <span class="badge text-bg-{{ $providerConnectivity['badge'] }}" title="{{ $providerConnectivity['message'] }}">
                <i class="bi bi-{{ $providerConnectivity['reachable'] ? 'shield-check' : 'shield-exclamation' }} me-1"></i>{{ $providerConnectivity['label'] }}
            </span>
        </div>
    </div>
    <a href="#start-workflow" class="btn btn-primary"><i class="bi bi-play-fill me-1"></i>Start Workflow</a>
    @if($compositionPlan)
        <a href="{{ route('workflows.compose.plans.show', $compositionPlan) }}" class="btn btn-outline-secondary" title="The AI composition plan this Workflow was built from">
            <i class="bi bi-magic me-1"></i>Composition plan #{{ $compositionPlan->id }}
        </a>
    @endif
</div>

@if($workflow->description)<p class="lead text-secondary fs-6">{{ $workflow->description }}</p>@endif

@unless($providerConnectivity['reachable'])
    <div class="alert alert-danger d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div>
            <div class="fw-semibold"><i class="bi bi-shield-exclamation me-1"></i>Workflow execution is currently unavailable</div>
            <div class="small">{{ $providerConnectivity['message'] }}</div>
        </div>
        @if(request()->user()->hasPermission('cloud_accounts.view_any'))
            <a href="{{ route('cloud-accounts.index') }}" class="btn btn-sm btn-outline-danger">View connectivity</a>
        @endif
    </div>
@endunless

<div class="card panel-card mb-4">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div><h2 class="h5 mb-0">Execution plan</h2><p class="small text-secondary mb-0">Each step is pinned to an immutable Blueprint version.</p></div>
        <code title="Definition checksum">{{ Str::limit($version->definition_checksum, 20) }}</code>
    </div>
    <div class="card-body">
        <div class="row g-3">
            @foreach($version->steps as $step)
                <div class="col-md-6 col-xl-3">
                    <div class="border rounded h-100 p-3 position-relative">
                        <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                            <span class="badge rounded-pill text-bg-primary">{{ $step->sequence + 1 }}</span>
                            @if($step->approval_required || $step->blueprintVersion->blueprint->requires_approval)<span class="badge text-bg-warning"><i class="bi bi-person-check me-1"></i>Approval</span>@endif
                        </div>
                        <h3 class="h6 mb-1">{{ $step->name }}</h3>
                        <a class="small" href="{{ route('blueprints.show', $step->blueprintVersion->blueprint) }}">
                            {{ $step->blueprintVersion->blueprint->label }} v{{ $step->blueprintVersion->version }}
                        </a>
                        <div class="small text-secondary mt-2"><code>{{ $step->step_key }}</code></div>
                        <div class="d-flex flex-wrap gap-1 mt-2">
                            @if($step->target_role)<span class="badge text-bg-info"><i class="bi bi-diagram-3 me-1"></i>{{ $step->target_role }}</span>@endif
                            <span class="badge text-bg-light border"><i class="bi bi-arrow-clockwise me-1"></i>{{ $step->retry_policy['max_attempts'] ?? 1 }} attempt{{ ($step->retry_policy['max_attempts'] ?? 1) === 1 ? '' : 's' }}</span>
                            @if($step->timeout_seconds)<span class="badge text-bg-light border"><i class="bi bi-clock me-1"></i>{{ $step->timeout_seconds }}s timeout</span>@endif
                        </div>
                        @if($step->condition)
                            <div class="small mt-2 p-2 rounded bg-warning-subtle border border-warning-subtle">
                                <div class="fw-semibold"><i class="bi bi-signpost-split me-1"></i>Conditional</div>
                                <code class="text-wrap">{{ $step->condition['source'] }}</code>
                                <div>{{ str($step->condition['operator'])->replace('_', ' ') }} <code>{{ json_encode($step->condition['value'], JSON_UNESCAPED_SLASHES) }}</code></div>
                            </div>
                        @endif
                        @if($step->input_mapping)
                            <details class="small mt-2">
                                <summary>Input mapping</summary>
                                <pre class="bg-light border rounded p-2 mt-2 mb-0 text-wrap">{{ json_encode($step->input_mapping, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                            </details>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
    </div>
</div>

<div class="row g-4 mb-4">
    <div class="col-lg-7">
        <div class="card panel-card h-100" id="start-workflow">
            <div class="card-header"><h2 class="h5 mb-0">Start Workflow</h2><p class="small text-secondary mb-0">Choose a compatible VM that you are permitted to manage.</p></div>
            <div class="card-body">
                @if($virtualMachines->isEmpty())
                    @if(! $providerConnectivity['reachable'])
                        <div class="alert alert-danger mb-0"><i class="bi bi-shield-exclamation me-1"></i>No target can be selected while the {{ strtoupper($provider ?? '') }} automation path is offline.</div>
                    @else
                        <div class="alert alert-warning mb-0"><i class="bi bi-exclamation-triangle me-1"></i>No manageable {{ strtoupper($provider ?? '') }} VM is running with an enabled cloud account and reachable IP address.</div>
                    @endif
                @else
                    <form method="post" action="{{ route('workflows.runs.store', $workflow) }}">
                        @csrf
                        <div class="mb-3">
                            <label for="virtual_machine_id" class="form-label fw-semibold">Target virtual machine</label>
                            <select class="form-select" id="virtual_machine_id" name="virtual_machine_id" required>
                                <option value="">Select a target…</option>
                                @foreach($virtualMachines as $virtualMachine)
                                    <option value="{{ $virtualMachine->id }}" @selected((string) old('virtual_machine_id') === (string) $virtualMachine->id)>
                                        {{ $virtualMachine->name }} · {{ $virtualMachine->group->name }} · {{ $virtualMachine->private_ip ?: $virtualMachine->public_ip }}
                                    </option>
                                @endforeach
                            </select>
                        </div>

                        @if($roles->isNotEmpty())
                            <h3 class="h6 mt-4">Node roles</h3>
                            <p class="small text-secondary mb-3">This Workflow binds steps to named node roles. For each role, provision new VMs when the plan declared a provisioning spec, or assign existing VMs.</p>
                            <div class="row g-3">
                            @foreach($roles as $role)
                                @php
                                    $roleSpec = $targetRoles[$role] ?? [];
                                    $provision = $roleSpec['provision'] ?? null;
                                    $count = $roleSpec['count'] ?? 1;
                                @endphp
                                <div class="col-md-6">
                                    <div class="border rounded p-3 h-100">
                                        <label class="form-label fw-semibold">{{ str($role)->replace('_', ' ')->title() }}</label>
                                        @if($provision)
                                            <div class="form-check">
                                                <input class="form-check-input role-mode" type="radio" name="target_set_mode[{{ $role }}]" id="target_provision_{{ $role }}" value="provision" data-role="{{ $role }}" @checked(old('target_set_mode.'.$role, 'provision') === 'provision')>
                                                <label class="form-check-label" for="target_provision_{{ $role }}">
                                                    Provision {{ $count }} new {{ strtoupper($provider ?? '') }} VM{{ $count === 1 ? '' : 's' }} — <code>{{ $provision['module_key'] }}</code>
                                                </label>
                                            </div>
                                            <div class="provision-fields" data-role="{{ $role }}">
                                                <input type="hidden" name="target_set[{{ $role }}][provision][count]" value="{{ $count }}">
                                                <input type="hidden" name="target_set[{{ $role }}][provision][module_key]" value="{{ $provision['module_key'] }}">
                                                <input type="hidden" name="target_set[{{ $role }}][provision][module_version]" value="{{ $provision['module_version'] }}">
                                                <input type="hidden" name="target_set[{{ $role }}][provision][cloud_account_id]" value="{{ $provision['cloud_account_id'] }}">
                                                @if(isset($provision['vm_group_id']))
                                                    <input type="hidden" name="target_set[{{ $role }}][provision][vm_group_id]" value="{{ $provision['vm_group_id'] }}">
                                                @endif
                                                @if(isset($provision['blueprint_version_id']))
                                                    <input type="hidden" name="target_set[{{ $role }}][provision][blueprint_version_id]" value="{{ $provision['blueprint_version_id'] }}">
                                                @endif
                                                @foreach($provision['inputs'] ?? [] as $inputKey => $inputValue)
                                                    <input type="hidden" name="target_set[{{ $role }}][provision][inputs][{{ $inputKey }}]" value="{{ is_scalar($inputValue) ? $inputValue : json_encode($inputValue) }}">
                                                @endforeach
                                                <div class="small text-secondary mt-1"><i class="bi bi-box-seam me-1"></i>Size {{ $provision['inputs']['size'] ?? '—' }} · Region {{ $provision['inputs']['region'] ?? '—' }}</div>
                                            </div>
                                            <div class="form-check mt-2">
                                                <input class="form-check-input role-mode" type="radio" name="target_set_mode[{{ $role }}]" id="target_existing_{{ $role }}" value="existing" data-role="{{ $role }}" @checked(old('target_set_mode.'.$role) === 'existing')>
                                                <label class="form-check-label" for="target_existing_{{ $role }}">Use an existing VM</label>
                                            </div>
                                        @endif
                                        <div class="existing-fields mt-2" data-role="{{ $role }}">
                                            <select class="form-select" id="target_set_{{ $role }}" name="target_set[{{ $role }}][]" @required(! $provision)>
                                                <option value="">Select a target…</option>
                                                @foreach($virtualMachines as $virtualMachine)
                                                    <option value="{{ $virtualMachine->id }}" @selected((string) old('target_set.'.$role.'.0') === (string) $virtualMachine->id)>
                                                        {{ $virtualMachine->name }} · {{ $virtualMachine->group->name }} · {{ $virtualMachine->private_ip ?: $virtualMachine->public_ip }}
                                                    </option>
                                                @endforeach
                                            </select>
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                            </div>
                        @endif

                        @if($inputProperties)
                            <h3 class="h6 mt-4">Workflow inputs</h3>
                            <div class="row g-3">
                            @foreach($inputProperties as $key => $definition)
                                @php
                                    $type = $definition['type'] ?? 'string';
                                    $label = $definition['title'] ?? str($key)->replace('_', ' ')->title();
                                    $isRequired = in_array($key, $requiredInputs, true);
                                    $oldValue = old('workflow_inputs.'.$key);
                                @endphp
                                <div class="{{ $type === 'object' || $type === 'array' ? 'col-12' : 'col-md-6' }}">
                                    <label class="form-label" for="workflow_input_{{ $key }}">{{ $label }} @if($isRequired)<span class="text-danger">*</span>@endif</label>
                                    @if(isset($definition['enum']) && is_array($definition['enum']))
                                        <select class="form-select" id="workflow_input_{{ $key }}" name="workflow_inputs[{{ $key }}]" @required($isRequired)>
                                            @unless($isRequired)<option value="">Use default</option>@endunless
                                            @foreach($definition['enum'] as $option)<option value="{{ $option }}" @selected((string) $oldValue === (string) $option)>{{ $option }}</option>@endforeach
                                        </select>
                                    @elseif($type === 'boolean')
                                        <input type="hidden" name="workflow_inputs[{{ $key }}]" value="0">
                                        <div class="form-check form-switch mt-2">
                                            <input class="form-check-input" type="checkbox" role="switch" id="workflow_input_{{ $key }}" name="workflow_inputs[{{ $key }}]" value="1" @checked(filter_var($oldValue, FILTER_VALIDATE_BOOL))>
                                            <label class="form-check-label" for="workflow_input_{{ $key }}">Enabled</label>
                                        </div>
                                    @elseif($type === 'object' || $type === 'array')
                                        <textarea class="form-control font-monospace" rows="4" id="workflow_input_{{ $key }}" name="workflow_inputs[{{ $key }}]" @required($isRequired) placeholder="Valid JSON">{{ $oldValue }}</textarea>
                                    @else
                                        <input class="form-control" type="{{ in_array($type, ['integer', 'number'], true) ? 'number' : 'text' }}" @if($type === 'number') step="any" @elseif($type === 'integer') step="1" @endif id="workflow_input_{{ $key }}" name="workflow_inputs[{{ $key }}]" value="{{ $oldValue }}" @required($isRequired)>
                                    @endif
                                    @if($definition['description'] ?? null)<div class="form-text">{{ $definition['description'] }}</div>@endif
                                </div>
                            @endforeach
                            </div>
                        @else
                            <div class="alert alert-light border small"><i class="bi bi-info-circle me-1"></i>This Workflow needs no run-level inputs. Step inputs are resolved from defaults and previous Blueprint outputs.</div>
                        @endif

                        <div class="d-flex justify-content-end mt-4">
                            <button type="submit" class="btn btn-primary" data-processing-label="Starting…"><i class="bi bi-play-fill me-1"></i>Start Workflow</button>
                        </div>
                    </form>
                @endif
                @if($blockedTargetCount > 0)
                    <div class="small text-danger mt-2"><i class="bi bi-shield-x me-1"></i>{{ $blockedTargetCount }} otherwise eligible target{{ $blockedTargetCount === 1 ? ' is' : 's are' }} hidden because the private automation path is offline.</div>
                @endif
            </div>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="card panel-card h-100">
            <div class="card-header"><h2 class="h5 mb-0">Version evidence</h2></div>
            <div class="card-body"><dl class="detail-list mb-0">
                <dt>Workflow version</dt><dd>{{ $version->version }}</dd>
                <dt>Published</dt><dd>{{ $version->published_at?->format('j M Y, H:i') }}</dd>
                <dt>Definition checksum</dt><dd><code class="text-break">{{ $version->definition_checksum }}</code></dd>
                <dt>Input contract</dt><dd>{{ count($inputProperties) }} declared fields</dd>
                <dt>Change log</dt><dd>{{ $version->change_log ?: 'No change log supplied.' }}</dd>
            </dl></div>
        </div>
    </div>
</div>

<div class="card panel-card">
    <div class="card-header"><h2 class="h5 mb-0">Runs of this Workflow</h2></div>
    <div class="table-responsive"><table class="table table-hover align-middle mb-0 card-responsive">
        <thead><tr><th>Run</th><th>Target</th><th>Started by</th><th>Progress</th><th>Status</th><th>Started</th></tr></thead>
        <tbody>
        @forelse($recentRuns as $run)
            <tr>
                <td data-label="Run"><a class="fw-semibold" href="{{ route('workflows.runs.show', $run) }}">#{{ $run->id }}</a></td>
                <td data-label="Target">{{ $run->virtualMachine?->name ?? 'Removed' }}</td>
                <td data-label="Started by">{{ $run->starter?->name ?? 'Unknown' }}</td>
                <td data-label="Progress">{{ $run->stepRuns->whereIn('status', ['succeeded', 'skipped'])->count() }} / {{ $run->stepRuns->count() }} steps</td>
                <td data-label="Status"><span class="badge text-bg-{{ $statusColour($run->status) }}">{{ str($run->status)->replace('_', ' ')->title() }}</span></td>
                <td data-label="Started">{{ $run->created_at->diffForHumans() }}</td>
            </tr>
        @empty
            <tr><td colspan="6" class="empty-state">This Workflow has not been run against a VM you can see.</td></tr>
        @endforelse
        </tbody>
    </table></div>
</div>
@endsection

@push('scripts')
<script>
    (function () {
        function applyRoleMode(role) {
            const mode = document.querySelector('input.role-mode[data-role="' + role + '"]:checked');
            const provision = mode ? mode.value === 'provision' : true;
            document.querySelectorAll('.provision-fields[data-role="' + role + '"] input').forEach((el) => {
                el.disabled = ! provision;
            });
            document.querySelectorAll('.existing-fields[data-role="' + role + '"] select').forEach((el) => {
                el.disabled = provision;
                el.required = ! provision;
            });
        }
        document.querySelectorAll('input.role-mode').forEach((radio) => {
            radio.addEventListener('change', () => applyRoleMode(radio.dataset.role));
            applyRoleMode(radio.dataset.role);
        });
    })();
</script>
@endpush
