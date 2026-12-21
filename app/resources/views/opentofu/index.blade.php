@extends('layouts.app')

@section('title', 'OpenTofu')

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
    <div>
        <div class="eyebrow">INFRASTRUCTURE AS CODE</div>
        <h1 class="page-title">OpenTofu deployments</h1>
        <p class="text-secondary mb-0">Plan, approve and apply versioned OpenTofu modules through controlled workers.</p>
    </div>
    <div class="d-flex align-items-center gap-2">
        <button type="button" class="btn btn-outline-primary" data-bs-toggle="modal" data-bs-target="#opentofuHelpGuide"><i class="bi bi-question-circle me-1"></i>Help guide</button>
        @if($diagnostics['available'] ?? false)
            <span class="badge bg-success-subtle text-success-emphasis border border-success-subtle px-3 py-2">
                <i class="bi bi-check-circle me-1"></i>OpenTofu {{ $diagnostics['version'] ?? 'ready' }}
            </span>
        @else
            <span class="badge bg-danger-subtle text-danger-emphasis border border-danger-subtle px-3 py-2">
                <i class="bi bi-exclamation-triangle me-1"></i>Worker unavailable
            </span>
        @endif
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-sm-4"><div class="card panel-card h-100"><div class="card-body"><div class="small text-secondary">Deployments</div><div class="fs-3 fw-semibold">{{ $stats['total'] }}</div></div></div></div>
    <div class="col-sm-4"><div class="card panel-card h-100"><div class="card-body"><div class="small text-secondary">Ready to plan</div><div class="fs-3 fw-semibold text-success">{{ $stats['ready'] }}</div></div></div></div>
    <div class="col-sm-4"><div class="card panel-card h-100"><div class="card-body"><div class="small text-secondary">Validation failed</div><div class="fs-3 fw-semibold text-danger">{{ $stats['failed'] }}</div></div></div></div>
</div>

<div class="row g-4">
    <div class="{{ $canPlan ? 'col-xl-8' : 'col-12' }}">
        <div class="card panel-card">
            <div class="card-header d-flex justify-content-between align-items-center">
                <div><h2 class="h5 mb-0">Managed deployments</h2><p class="small text-secondary mb-0">Persistent OpenTofu workspaces and their latest validation state.</p></div>
                <span class="badge text-bg-primary">Multi-cloud</span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0 card-responsive">
                    <thead><tr><th>Deployment</th><th>Cloud</th><th>Module</th><th>Runs</th><th>Status</th><th>Updated</th></tr></thead>
                    <tbody>
                    @forelse($deployments as $deployment)
                        @php
                            $statusClass = match($deployment->status) {
                                'ready' => 'success',
                                'awaiting_approval' => 'warning',
                                'applying' => 'primary',
                                'active' => 'success',
                                'failed' => 'danger',
                                default => 'secondary',
                            };
                            $cloud = match($deployment->cloud_provider) {
                                'aws' => ['label' => 'Amazon Web Services', 'short' => 'AWS', 'class' => 'aws'],
                                'azure' => ['label' => 'Microsoft Azure', 'short' => 'Azure', 'class' => 'azure'],
                                'gcp' => ['label' => 'Google Cloud Platform', 'short' => 'GCP', 'class' => 'gcp'],
                                default => ['label' => str($deployment->cloud_provider)->headline()->toString(), 'short' => strtoupper($deployment->cloud_provider), 'class' => 'other'],
                            };
                        @endphp
                        <tr>
                            <td data-label="Deployment"><a href="{{ route('opentofu.show', $deployment) }}" class="fw-semibold text-decoration-none">{{ $deployment->name }}</a><div class="small text-secondary">{{ Str::limit($deployment->description, 60) }}</div></td>
                            <td data-label="Cloud">
                                <div class="cloud-provider cloud-provider-{{ $cloud['class'] }}" aria-label="{{ $cloud['label'] }} cloud account">
                                    <span class="cloud-provider-icon" aria-hidden="true"><i class="bi bi-cloud-fill"></i></span>
                                    <span class="cloud-provider-copy"><span class="cloud-provider-name" title="{{ $cloud['label'] }}">{{ $cloud['short'] }}</span><span class="cloud-provider-account">{{ $deployment->cloudAccount?->name }}</span></span>
                                </div>
                            </td>
                            <td data-label="Module"><code>{{ $deployment->module_key }}</code><div class="small text-secondary">v{{ $deployment->module_version }}</div></td>
                            <td data-label="Runs">{{ $deployment->runs_count }}@if($deployment->latestRun)<div class="small text-secondary">Latest: {{ $deployment->latestRun->status }}</div>@if($deployment->latestRun->status === 'failed' && $deployment->latestRun->error_summary)<div class="small text-danger mt-1" title="{{ $deployment->latestRun->error_summary }}">{{ Str::limit($deployment->latestRun->error_summary, 100) }}</div>@endif @endif</td>
                            <td data-label="Status"><span class="badge text-bg-{{ $statusClass }}">{{ str($deployment->status)->replace('_', ' ')->title() }}</span></td>
                            <td data-label="Updated"><span title="{{ $deployment->updated_at->format('d M Y H:i:s') }}">{{ $deployment->updated_at->diffForHumans() }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="empty-state"><i class="bi bi-boxes fs-2 d-block mb-2"></i>No OpenTofu deployments yet.@if($canPlan) Create the first controlled deployment using the form.@endif</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            @if($deployments->hasPages())<div class="card-footer bg-white">{{ $deployments->links() }}</div>@endif
        </div>
    </div>

    @if($canPlan)
    <div class="col-xl-4">
        <div class="card panel-card">
            <div class="card-header"><h2 class="h5 mb-0">New deployment</h2><p class="small text-secondary mb-0">Creates a workspace record. Planning and apply remain separate approved actions.</p></div>
            <div class="card-body">
                @if($accounts->isEmpty())
                    <div class="alert alert-warning small mb-0"><i class="bi bi-exclamation-triangle me-1"></i>An enabled Azure, AWS, or GCP account is required before creating a deployment.</div>
                @else
                    <form method="post" action="{{ route('opentofu.store') }}">
                        @csrf
                        <div class="mb-3"><label for="iac_name" class="form-label">Deployment name</label><input id="iac_name" name="name" class="form-control" value="{{ old('name') }}" minlength="3" maxlength="128" placeholder="Production network validation" required></div>
                        <div class="mb-3"><label for="iac_account" class="form-label">Cloud account</label><select id="iac_account" name="cloud_account_id" class="form-select" required><option value="">Select an account…</option>@foreach($accounts as $account)<option value="{{ $account->id }}" data-provider="{{ $account->provider }}" data-region="{{ $account->settings['aws_default_region'] ?? '' }}" data-key-name="{{ $account->connectivity_config['key_name'] ?? 'intelliconops-key' }}" data-azure-region="{{ $account->groups->first()?->region ?? $account->connectivity_config['location'] ?? '' }}" data-resource-group="{{ $account->groups->first()?->resource_group_name ?? '' }}" data-gcp-project="{{ $account->settings['gcp_project_id'] ?? '' }}" data-gcp-region="{{ $account->settings['gcp_default_region'] ?? $account->groups->first()?->region ?? '' }}" data-gcp-service-account="{{ $account->settings['gcp_service_account_email'] ?? '' }}" @selected(old('cloud_account_id') == $account->id)>{{ strtoupper($account->provider) }} · {{ $account->name }}</option>@endforeach</select></div>
                        <div class="mb-3"><label for="iac_description" class="form-label">Description <span class="text-secondary">(optional)</span></label><textarea id="iac_description" name="description" class="form-control" rows="3" maxlength="2000">{{ old('description') }}</textarea></div>
                        <div class="mb-3"><label for="iac_module" class="form-label">Controlled module</label><select id="iac_module" name="module_key" class="form-select" required><option value="core/validation" @selected(old('module_key') === 'core/validation')>Validation only</option><option value="core/test-resource" @selected(old('module_key') === 'core/test-resource')>Phase 5 test resource</option><option value="aws/linux_vm" @selected(old('module_key') === 'aws/linux_vm')>AWS · Ubuntu 24.04 Linux VM</option><option value="azure/linux_vm" @selected(old('module_key') === 'azure/linux_vm')>Azure · Ubuntu 24.04 Linux VM</option><option value="gcp/linux_vm" @selected(old('module_key') === 'gcp/linux_vm')>GCP · Ubuntu 24.04 Compute Engine VM</option></select><div class="form-text">Cloud VM plans can create billable infrastructure, but apply always requires approval.</div></div>
                        <div id="aws-vm-inputs" class="border rounded p-3 mb-3 d-none">
                            <div class="fw-semibold mb-3"><i class="bi bi-cloud me-1"></i>AWS Linux VM</div>
                            <div class="mb-3"><label for="aws_vm_name" class="form-label">Instance name</label><input id="aws_vm_name" name="inputs[name]" class="form-control" value="{{ old('inputs.name') }}" minlength="3" maxlength="128" placeholder="prod-app-01"></div>
                            <div class="row g-2 mb-3"><div class="col-sm-6"><label for="aws_region" class="form-label">Region</label><input id="aws_region" name="inputs[region]" class="form-control" value="{{ old('inputs.region') }}" placeholder="eu-west-2"></div><div class="col-sm-6"><label for="aws_instance_type" class="form-label">Instance type</label><select id="aws_instance_type" name="inputs[instance_type]" class="form-select">@foreach(['t4g.nano','t4g.micro','t4g.small','t4g.medium','t3.nano','t3.micro','t3.small'] as $size)<option value="{{ $size }}" @selected(old('inputs.instance_type', 't4g.micro') === $size)>{{ $size }}</option>@endforeach</select></div></div>
                            <div class="mb-3"><label for="aws_image" class="form-label">Image</label><select id="aws_image" name="inputs[image]" class="form-select"><option value="ubuntu-24.04">Ubuntu Server 24.04 LTS (latest regional AMI)</option></select></div>
                            <div class="mb-3">
                                <label for="aws_subnet" class="form-label">Subnet</label>
                                <div class="input-group">
                                    <select id="aws_subnet" name="inputs[subnet_id]" class="form-select" data-selected="{{ old('inputs.subnet_id') }}">
                                        <option value="">Select an AWS account and region first…</option>
                                        @if(old('inputs.subnet_id'))<option value="{{ old('inputs.subnet_id') }}" selected>Previously selected subnet</option>@endif
                                    </select>
                                    <button id="aws_subnet_refresh" class="btn btn-outline-secondary" type="button" title="Reload available subnets"><i class="bi bi-arrow-clockwise"></i><span class="visually-hidden">Reload available subnets</span></button>
                                </div>
                                <div id="aws_subnet_status" class="form-text">Subnets are loaded securely from the selected AWS connection.</div>
                            </div>
                            <div class="mb-3">
                                <label for="aws_security_group" class="form-label">Security group</label>
                                <div class="input-group">
                                    <select id="aws_security_group" name="inputs[security_group_id]" class="form-select" data-selected="{{ old('inputs.security_group_id') }}">
                                        <option value="">Select an AWS account and region first…</option>
                                        @if(old('inputs.security_group_id'))<option value="{{ old('inputs.security_group_id') }}" selected>Previously selected security group</option>@endif
                                    </select>
                                    <button id="aws_security_group_refresh" class="btn btn-outline-secondary" type="button" title="Reload available security groups"><i class="bi bi-arrow-clockwise"></i><span class="visually-hidden">Reload available security groups</span></button>
                                </div>
                                <div id="aws_security_group_status" class="form-text text-warning">Use the dedicated workload security group — never the WireGuard router SG.</div>
                            </div>
                            <div class="row g-2 mb-3"><div class="col-sm-7"><label for="aws_key_name" class="form-label">SSH key pair</label><input id="aws_key_name" name="inputs[key_name]" class="form-control" value="{{ old('inputs.key_name') }}" placeholder="intelliconops-key"></div><div class="col-sm-5"><label for="aws_root_volume" class="form-label">Root disk (GiB)</label><input id="aws_root_volume" name="inputs[root_volume_gb]" type="number" class="form-control" value="{{ old('inputs.root_volume_gb', 32) }}" min="16" max="1024"></div></div>
                            <div class="row g-2 mb-3"><div class="col-sm-6"><label for="aws_environment_tag" class="form-label">Environment tag</label><input id="aws_environment_tag" name="inputs[tags][Environment]" class="form-control" value="{{ old('inputs.tags.Environment') }}" maxlength="256" placeholder="production"></div><div class="col-sm-6"><label for="aws_application_tag" class="form-label">Application tag</label><input id="aws_application_tag" name="inputs[tags][Application]" class="form-control" value="{{ old('inputs.tags.Application') }}" maxlength="256" placeholder="web"></div></div>
                            <input type="hidden" name="inputs[associate_public_ip]" value="0">
                            <div class="form-check"><input id="aws_public_ip" name="inputs[associate_public_ip]" class="form-check-input" type="checkbox" value="1" @checked(old('inputs.associate_public_ip'))><label for="aws_public_ip" class="form-check-label">Assign a public IPv4 address</label><div class="form-text">Off by default. Prefer the configured private connectivity path.</div></div>
                        </div>
                        <div id="azure-vm-inputs" class="border rounded p-3 mb-3 d-none">
                            <div class="fw-semibold mb-3"><i class="bi bi-microsoft me-1"></i>Azure Linux VM</div>
                            <div class="mb-3"><label for="azure_vm_name" class="form-label">Virtual machine name</label><input id="azure_vm_name" name="inputs[name]" class="form-control" value="{{ old('inputs.name') }}" minlength="3" maxlength="63" pattern="[a-z][a-z0-9-]{2,62}" placeholder="prod-app-01"></div>
                            <div class="row g-2 mb-3"><div class="col-sm-6"><label for="azure_region" class="form-label">Region</label><input id="azure_region" name="inputs[region]" class="form-control" value="{{ old('inputs.region') }}" placeholder="uksouth"></div><div class="col-sm-6"><label for="azure_size" class="form-label">VM size</label><select id="azure_size" name="inputs[size]" class="form-select">@foreach(['Standard_B1s','Standard_B2ats_v2','Standard_B2s','Standard_B2ms','Standard_D2s_v3','Standard_D2s_v4','Standard_D2s_v5'] as $size)<option value="{{ $size }}" @selected(old('inputs.size', 'Standard_B2ats_v2') === $size)>{{ $size }}</option>@endforeach</select></div></div>
                            <div class="mb-3"><label for="azure_resource_group" class="form-label">Resource group</label><input id="azure_resource_group" name="inputs[resource_group_name]" class="form-control" value="{{ old('inputs.resource_group_name') }}" maxlength="90" placeholder="rg-production"></div>
                            <div class="mb-3"><label for="azure_image" class="form-label">Image</label><select id="azure_image" name="inputs[image]" class="form-select"><option value="ubuntu-24.04">Canonical Ubuntu Server 24.04 LTS</option></select></div>
                            <div class="mb-3">
                                <label for="azure_subnet" class="form-label">Subnet</label>
                                <div class="input-group">
                                    <select id="azure_subnet" name="inputs[subnet_id]" class="form-select" data-selected="{{ old('inputs.subnet_id') }}">
                                        <option value="">Select an Azure account and region first…</option>
                                        @if(old('inputs.subnet_id'))<option value="{{ old('inputs.subnet_id') }}" selected>Previously selected subnet</option>@endif
                                    </select>
                                    <button id="azure_subnet_refresh" class="btn btn-outline-secondary" type="button" title="Reload available subnets"><i class="bi bi-arrow-clockwise"></i><span class="visually-hidden">Reload available subnets</span></button>
                                </div>
                                <div id="azure_subnet_status" class="form-text">Subnets are loaded securely from the selected Azure connection.</div>
                            </div>
                            <div class="row g-2 mb-3"><div class="col-sm-7"><label class="form-label">SSH key</label><input class="form-control" value="Platform automation key" disabled><input type="hidden" name="inputs[ssh_key_reference]" value="platform-automation"></div><div class="col-sm-5"><label for="azure_root_volume" class="form-label">OS disk (GiB)</label><input id="azure_root_volume" name="inputs[root_volume_gb]" type="number" class="form-control" value="{{ old('inputs.root_volume_gb', 32) }}" min="30" max="2048"></div></div>
                            <div class="row g-2 mb-3"><div class="col-sm-6"><label for="azure_environment_tag" class="form-label">Environment tag</label><input id="azure_environment_tag" name="inputs[tags][Environment]" class="form-control" value="{{ old('inputs.tags.Environment') }}" maxlength="256" placeholder="production"></div><div class="col-sm-6"><label for="azure_application_tag" class="form-label">Application tag</label><input id="azure_application_tag" name="inputs[tags][Application]" class="form-control" value="{{ old('inputs.tags.Application') }}" maxlength="256" placeholder="web"></div></div>
                            <input type="hidden" name="inputs[associate_public_ip]" value="0">
                            <div class="form-check"><input id="azure_public_ip" name="inputs[associate_public_ip]" class="form-check-input" type="checkbox" value="1" @checked(old('inputs.associate_public_ip'))><label for="azure_public_ip" class="form-check-label">Create a Standard public IPv4 address</label><div class="form-text">Off by default. Prefer the configured private connectivity path.</div></div>
                        </div>
                        <div id="gcp-vm-inputs" class="border rounded p-3 mb-3 d-none">
                            <div class="fw-semibold mb-3"><i class="bi bi-google me-1"></i>GCP Compute Engine VM</div>
                            <div class="mb-3"><label for="gcp_vm_name" class="form-label">Instance name</label><input id="gcp_vm_name" name="inputs[name]" class="form-control" value="{{ old('inputs.name') }}" minlength="3" maxlength="63" pattern="[a-z][a-z0-9-]{1,61}[a-z0-9]" placeholder="prod-app-01"></div>
                            <div class="mb-3"><label for="gcp_project_display" class="form-label">Project</label><input id="gcp_project_display" class="form-control font-monospace" value="{{ old('inputs.project_id') }}" disabled><input id="gcp_project" name="inputs[project_id]" type="hidden" value="{{ old('inputs.project_id') }}"></div>
                            <div class="row g-2 mb-3"><div class="col-sm-6"><label for="gcp_region" class="form-label">Region</label><input id="gcp_region" name="inputs[region]" class="form-control" value="{{ old('inputs.region') }}" placeholder="europe-west2"></div><div class="col-sm-6"><label for="gcp_zone" class="form-label">Zone</label><input id="gcp_zone" name="inputs[zone]" class="form-control" value="{{ old('inputs.zone') }}" placeholder="europe-west2-a"></div></div>
                            <div class="mb-3">
                                <label for="gcp_machine_type" class="form-label">Machine type</label>
                                <div class="input-group"><select id="gcp_machine_type" name="inputs[machine_type]" class="form-select" data-selected="{{ old('inputs.machine_type', 'e2-micro') }}"><option value="">Select a GCP account and zone first…</option></select><button id="gcp_machine_type_refresh" class="btn btn-outline-secondary" type="button" title="Reload approved machine types"><i class="bi bi-arrow-clockwise"></i><span class="visually-hidden">Reload approved machine types</span></button></div>
                                <div id="gcp_machine_type_status" class="form-text">Only approved machine types available in the selected zone are shown.</div>
                            </div>
                            <div class="mb-3"><label for="gcp_image" class="form-label">Image</label><select id="gcp_image" name="inputs[image]" class="form-select"><option value="ubuntu-24.04">Canonical Ubuntu Server 24.04 LTS</option></select></div>
                            <div class="mb-3">
                                <label for="gcp_subnetwork" class="form-label">VPC subnetwork</label>
                                <div class="input-group"><select id="gcp_subnetwork" name="inputs[subnetwork]" class="form-select" data-selected="{{ old('inputs.subnetwork') }}"><option value="">Select a GCP account and region first…</option></select><button id="gcp_subnetwork_refresh" class="btn btn-outline-secondary" type="button" title="Reload available subnetworks"><i class="bi bi-arrow-clockwise"></i><span class="visually-hidden">Reload available subnetworks</span></button></div>
                                <div id="gcp_subnetwork_status" class="form-text">Subnetworks are loaded securely from the selected GCP connection.</div>
                            </div>
                            <div class="mb-3"><label for="gcp_service_account_display" class="form-label">VM service account</label><input id="gcp_service_account_display" class="form-control font-monospace" value="{{ old('inputs.service_account_email') }}" disabled><input id="gcp_service_account" name="inputs[service_account_email]" type="hidden" value="{{ old('inputs.service_account_email') }}"><div class="form-text">Uses the service account already approved for this cloud connection.</div></div>
                            <div class="row g-2 mb-3"><div class="col-sm-7"><label class="form-label">SSH key</label><input class="form-control" value="Platform automation key" disabled><input type="hidden" name="inputs[ssh_key_reference]" value="platform-automation"></div><div class="col-sm-5"><label for="gcp_root_volume" class="form-label">Boot disk (GiB)</label><input id="gcp_root_volume" name="inputs[root_volume_gb]" type="number" class="form-control" value="{{ old('inputs.root_volume_gb', 20) }}" min="10" max="2048"></div></div>
                            <div class="row g-2 mb-3"><div class="col-sm-6"><label for="gcp_environment_label" class="form-label">Environment label</label><input id="gcp_environment_label" name="inputs[labels][environment]" class="form-control" value="{{ old('inputs.labels.environment') }}" maxlength="63" pattern="[a-z0-9][a-z0-9_-]{0,62}" placeholder="production"></div><div class="col-sm-6"><label for="gcp_application_label" class="form-label">Application label</label><input id="gcp_application_label" name="inputs[labels][application]" class="form-control" value="{{ old('inputs.labels.application') }}" maxlength="63" pattern="[a-z0-9][a-z0-9_-]{0,62}" placeholder="web"></div></div>
                            <input type="hidden" name="inputs[associate_public_ip]" value="0">
                            <div class="form-check"><input id="gcp_public_ip" name="inputs[associate_public_ip]" class="form-check-input" type="checkbox" value="1" @checked(old('inputs.associate_public_ip'))><label for="gcp_public_ip" class="form-check-label">Create a regional public IPv4 address</label><div class="form-text">Off by default. Prefer the configured private connectivity path.</div></div>
                        </div>
                        <input type="hidden" name="module_version" value="1.0.0">
                        <div class="rounded bg-light border p-3 small mb-3"><div class="fw-semibold"><i class="bi bi-shield-check me-1 text-success"></i>Image-controlled catalogue</div><span class="text-secondary">Only reviewed, versioned modules can be selected. Raw HCL and commands are not accepted.</span></div>
                        <button class="btn btn-primary w-100"><i class="bi bi-plus-lg me-1"></i>Create deployment</button>
                    </form>
                @endif
            </div>
        </div>
    </div>
    @endif
</div>

<div class="modal fade" id="opentofuHelpGuide" tabindex="-1" aria-labelledby="opentofuHelpGuideTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content border-0 shadow">
            <div class="modal-header">
                <div><div class="eyebrow">INFRASTRUCTURE AS CODE</div><h2 class="modal-title h4" id="opentofuHelpGuideTitle">OpenTofu deployments guide</h2></div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <ul class="nav nav-tabs mb-4" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link active" id="opentofu-overview-tab" data-bs-toggle="tab" data-bs-target="#opentofu-overview" type="button" role="tab" aria-controls="opentofu-overview" aria-selected="true"><i class="bi bi-map me-1"></i>OpenTofu vs Blueprints</button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="opentofu-howto-tab" data-bs-toggle="tab" data-bs-target="#opentofu-howto" type="button" role="tab" aria-controls="opentofu-howto" aria-selected="false"><i class="bi bi-diagram-3 me-1"></i>How OpenTofu works</button>
                    </li>
                </ul>

                <div class="tab-content">
                    <div class="tab-pane fade show active" id="opentofu-overview" role="tabpanel" aria-labelledby="opentofu-overview-tab">
                        <div class="alert alert-primary"><strong>Two ways to provision a VM.</strong> IntelliconOps can create a virtual machine either through a governed <strong>Blueprint workflow</strong>, which calls the public cloud API directly, or through an <strong>OpenTofu deployment</strong>, which uses declarative Infrastructure as Code. Both are reviewed, audited and land in inventory — they differ in how the work is defined and controlled.</div>

                        <div class="row g-3">
                            <div class="col-md-6"><div class="border rounded p-3 h-100">
                                <h3 class="h6"><i class="bi bi-diagram-3 text-primary me-1"></i>Blueprint → public cloud API</h3>
                                <p class="small text-secondary mb-2">A Blueprint is a versioned workflow of steps. A job runs those steps in order, using the provider's public API to create the VM and then running automation such as Ansible configuration and health checks.</p>
                                <ul class="small text-secondary mb-0 ps-3">
                                    <li>One governed request that provisions <em>and</em> configures the machine end-to-end.</li>
                                    <li>Approval and audit happen at the job/workflow level.</li>
                                    <li>Best for repeatable build flows: create → configure → verify.</li>
                                </ul>
                            </div></div>
                            <div class="col-md-6"><div class="border rounded p-3 h-100">
                                <h3 class="h6"><i class="bi bi-boxes text-success me-1"></i>OpenTofu → Infrastructure as Code</h3>
                                <p class="small text-secondary mb-2">An OpenTofu deployment declares the desired infrastructure using a reviewed, versioned module. OpenTofu reconciles the cloud to that declaration and keeps a state record of everything it manages.</p>
                                <ul class="small text-secondary mb-0 ps-3">
                                    <li>Saved, encrypted plans that must be approved before anything changes.</li>
                                    <li>Drift detection and a governed, typed-confirmation destroy path.</li>
                                    <li>Best for declarative, state-managed infrastructure you intend to keep and reconcile.</li>
                                </ul>
                            </div></div>
                        </div>

                        <h3 class="h5 mt-4">Which one should you use?</h3>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle mb-0">
                                <thead><tr><th>Goal</th><th>Use</th></tr></thead>
                                <tbody>
                                    <tr><td>Provision a VM and immediately configure and verify it as one automated flow</td><td><strong>Blueprint</strong> (cloud API)</td></tr>
                                    <tr><td>Declare infrastructure as versioned modules with saved-plan review</td><td><strong>OpenTofu</strong></td></tr>
                                    <tr><td>Detect drift between the cloud and your intended state over time</td><td><strong>OpenTofu</strong></td></tr>
                                    <tr><td>Run prompt-led, step-by-step automation beyond just creating the VM</td><td><strong>Blueprint</strong> (cloud API)</td></tr>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div class="tab-pane fade" id="opentofu-howto" role="tabpanel" aria-labelledby="opentofu-howto-tab">
                        <div class="row g-3 mb-4">
                            <div class="col-md-6"><div class="border rounded p-3 h-100"><h3 class="h6"><i class="bi bi-lightning-charge-fill text-primary me-1"></i>What OpenTofu does</h3><p class="small text-secondary mb-0">OpenTofu keeps a state record of every resource it manages and compares that state with the desired configuration. From one deployment you can validate, plan, apply, drift-check and — with separate approval — destroy infrastructure, with a full audit history.</p></div></div>
                            <div class="col-md-6"><div class="border rounded p-3 h-100"><h3 class="h6"><i class="bi bi-shield-check text-success me-1"></i>How IntelliconOps keeps it safe</h3><ul class="small text-secondary mb-0 ps-3"><li>Only an image-controlled catalogue of reviewed, versioned modules is accepted — never raw HCL or shell commands.</li><li>Plans are saved, encrypted and immutable; approval applies that exact plan.</li><li>Apply and destroy are separate permissions and separate approval steps.</li></ul></div></div>
                        </div>

                        <h3 class="h5">The controlled lifecycle</h3>
                        <ol class="small">
                            <li class="mb-2"><strong>Create</strong> — a deployment workspace with a name, cloud account, module and inputs. No cloud resources are created yet.</li>
                            <li class="mb-2"><strong>Validate</strong> — checks that the configuration is safe and well-formed. No cloud resources are changed.</li>
                            <li class="mb-2"><strong>Plan</strong> — calculates and saves an encrypted preview of proposed changes (add / change / replace / destroy). No cloud resources are changed.</li>
                            <li class="mb-2"><strong>Review &amp; approve</strong> — an authorized user reviews the saved plan and approves it. Only that exact plan can be applied.</li>
                            <li class="mb-2"><strong>Apply</strong> — applies the approved plan and synchronizes managed resources into inventory.</li>
                            <li class="mb-0"><strong>Drift &amp; destroy</strong> — compare live infrastructure with the configuration at any time; removal requires a separate reviewed destroy plan and typed confirmation.</li>
                        </ol>

                        <h3 class="h5 mt-4">Creating a new deployment</h3>
                        <p class="small">Use the <strong>New deployment</strong> form. If you cannot see it, ask an administrator for the <em>Create and validate OpenTofu deployments</em> permission.</p>
                        <ol class="small">
                            <li class="mb-2"><strong>Deployment name</strong> — a short, unique label for this workspace.</li>
                            <li class="mb-2"><strong>Cloud account</strong> — an enabled Azure, AWS or GCP connection. Subnets and security groups are loaded securely from the selected account.</li>
                            <li class="mb-2"><strong>Description</strong> — optional context shown in the deployments table.</li>
                            <li class="mb-2"><strong>Controlled module</strong> — choose <strong>Validation only</strong> for a dry-run workspace, or a provider Linux VM module to provision a real machine.</li>
                            <li class="mb-2"><strong>Provider inputs</strong> — for a VM, fill in region, size, subnet, security group and tags. Public IPs are off by default; prefer the private connectivity path.</li>
                            <li class="mb-0"><strong>Create deployment</strong> — you are taken to the deployment page, where validation, planning, approval and apply happen as separate steps.</li>
                        </ol>

                        <div class="alert alert-warning small mt-4 mb-0"><i class="bi bi-exclamation-triangle me-1"></i><strong>Creating a deployment is non-billable.</strong> Cloud resources — and costs — only appear after an approved plan is applied. Cloud VM plans can create billable infrastructure.</div>
                    </div>
                </div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-primary" data-bs-dismiss="modal">Got it</button></div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const module = document.getElementById('iac_module');
    const account = document.getElementById('iac_account');
    const awsFields = document.getElementById('aws-vm-inputs');
    const azureFields = document.getElementById('azure-vm-inputs');
    const gcpFields = document.getElementById('gcp-vm-inputs');
    const awsRegion = document.getElementById('aws_region');
    const keyName = document.getElementById('aws_key_name');
    const awsSubnet = document.getElementById('aws_subnet');
    const awsSubnetStatus = document.getElementById('aws_subnet_status');
    const awsSubnetRefresh = document.getElementById('aws_subnet_refresh');
    const awsSecurityGroup = document.getElementById('aws_security_group');
    const awsSecurityGroupStatus = document.getElementById('aws_security_group_status');
    const awsSecurityGroupRefresh = document.getElementById('aws_security_group_refresh');
    const azureRegion = document.getElementById('azure_region');
    const resourceGroup = document.getElementById('azure_resource_group');
    const azureSubnet = document.getElementById('azure_subnet');
    const subnetStatus = document.getElementById('azure_subnet_status');
    const subnetRefresh = document.getElementById('azure_subnet_refresh');
    const gcpProject = document.getElementById('gcp_project');
    const gcpProjectDisplay = document.getElementById('gcp_project_display');
    const gcpRegion = document.getElementById('gcp_region');
    const gcpZone = document.getElementById('gcp_zone');
    const gcpServiceAccount = document.getElementById('gcp_service_account');
    const gcpServiceAccountDisplay = document.getElementById('gcp_service_account_display');
    const gcpSubnetwork = document.getElementById('gcp_subnetwork');
    const gcpSubnetworkStatus = document.getElementById('gcp_subnetwork_status');
    const gcpSubnetworkRefresh = document.getElementById('gcp_subnetwork_refresh');
    const gcpMachineType = document.getElementById('gcp_machine_type');
    const gcpMachineTypeStatus = document.getElementById('gcp_machine_type_status');
    const gcpMachineTypeRefresh = document.getElementById('gcp_machine_type_refresh');
    const subnetBaseUrl = @json(url('/opentofu/cloud-accounts'));
    let subnetRequest = null;
    let gcpSubnetRequest = null;
    let gcpMachineTypeRequest = null;
    let awsSubnetRequest = null;
    let awsSecurityGroupRequest = null;
    const toggleFields = (container, enabled, optionalIds) => {
        container.classList.toggle('d-none', !enabled);
        container.querySelectorAll('input, select').forEach(input => {
            if (input.classList.contains('form-control') && input.disabled && !input.name) return;
            input.disabled = !enabled;
            input.required = enabled && input.type !== 'hidden' && !optionalIds.includes(input.id);
        });
    };
    const loadAwsSubnets = async () => {
        const selectedAccount = account.value;
        if (module.value !== 'aws/linux_vm' || !selectedAccount || account.selectedOptions[0]?.dataset.provider !== 'aws') return;
        if (awsSubnetRequest) awsSubnetRequest.abort();
        const requestController = new AbortController();
        awsSubnetRequest = requestController;
        const previous = awsSubnet.value || awsSubnet.dataset.selected || '';
        awsSubnet.disabled = true;
        awsSubnetRefresh.disabled = true;
        awsSubnet.innerHTML = '<option value="">Loading AWS subnets…</option>';
        awsSubnetStatus.textContent = 'Querying the selected AWS connection…';
        try {
            const params = new URLSearchParams();
            if (awsRegion.value) params.set('region', awsRegion.value);
            const response = await fetch(`${subnetBaseUrl}/${encodeURIComponent(selectedAccount)}/subnets?${params}`, {
                headers: {'Accept': 'application/json'},
                signal: requestController.signal,
            });
            const payload = await response.json();
            if (!response.ok) throw new Error(payload.message || 'AWS subnets could not be loaded.');
            awsSubnet.innerHTML = '<option value="">Select a subnet…</option>';
            (payload.data || []).forEach(subnet => {
                const option = document.createElement('option');
                option.value = subnet.id;
                option.textContent = subnet.label;
                if (subnet.id.toLowerCase() === previous.toLowerCase()) option.selected = true;
                awsSubnet.appendChild(option);
            });
            awsSubnetStatus.textContent = payload.data?.length
                ? `${payload.data.length} available subnet${payload.data.length === 1 ? '' : 's'} loaded.`
                : 'No IntelliconOps-managed subnets were found in this region.';
        } catch (error) {
            if (error.name === 'AbortError') return;
            awsSubnet.innerHTML = '<option value="">Unable to load subnets — retry</option>';
            awsSubnetStatus.textContent = error.message;
        } finally {
            if (awsSubnetRequest === requestController) {
                awsSubnet.disabled = module.value !== 'aws/linux_vm';
                awsSubnetRefresh.disabled = module.value !== 'aws/linux_vm';
                awsSubnetRequest = null;
            }
        }
    };
    const loadAwsSecurityGroups = async () => {
        const selectedAccount = account.value;
        if (module.value !== 'aws/linux_vm' || !selectedAccount || account.selectedOptions[0]?.dataset.provider !== 'aws') return;
        if (awsSecurityGroupRequest) awsSecurityGroupRequest.abort();
        const requestController = new AbortController();
        awsSecurityGroupRequest = requestController;
        const previous = awsSecurityGroup.value || awsSecurityGroup.dataset.selected || '';
        awsSecurityGroup.disabled = true;
        awsSecurityGroupRefresh.disabled = true;
        awsSecurityGroup.innerHTML = '<option value="">Loading AWS security groups…</option>';
        awsSecurityGroupStatus.textContent = 'Querying the selected AWS connection…';
        try {
            const params = new URLSearchParams();
            if (awsRegion.value) params.set('region', awsRegion.value);
            const response = await fetch(`${subnetBaseUrl}/${encodeURIComponent(selectedAccount)}/security-groups?${params}`, {
                headers: {'Accept': 'application/json'},
                signal: requestController.signal,
            });
            const payload = await response.json();
            if (!response.ok) throw new Error(payload.message || 'AWS security groups could not be loaded.');
            awsSecurityGroup.innerHTML = '<option value="">Select a security group…</option>';
            (payload.data || []).forEach(group => {
                const option = document.createElement('option');
                option.value = group.id;
                option.textContent = group.label;
                if (group.id.toLowerCase() === previous.toLowerCase() || (!previous && group.recommended)) option.selected = true;
                awsSecurityGroup.appendChild(option);
            });
            awsSecurityGroupStatus.textContent = payload.data?.length
                ? `${payload.data.length} available security group${payload.data.length === 1 ? '' : 's'} loaded. Use the dedicated workload SG, not the router SG.`
                : 'No usable security groups were found in this region.';
        } catch (error) {
            if (error.name === 'AbortError') return;
            awsSecurityGroup.innerHTML = '<option value="">Unable to load security groups — retry</option>';
            awsSecurityGroupStatus.textContent = error.message;
        } finally {
            if (awsSecurityGroupRequest === requestController) {
                awsSecurityGroup.disabled = module.value !== 'aws/linux_vm';
                awsSecurityGroupRefresh.disabled = module.value !== 'aws/linux_vm';
                awsSecurityGroupRequest = null;
            }
        }
    };
    const loadAzureSubnets = async () => {
        const selectedAccount = account.value;
        if (module.value !== 'azure/linux_vm' || !selectedAccount || account.selectedOptions[0]?.dataset.provider !== 'azure') return;
        if (subnetRequest) subnetRequest.abort();
        const requestController = new AbortController();
        subnetRequest = requestController;
        const previous = azureSubnet.value || azureSubnet.dataset.selected || '';
        azureSubnet.disabled = true;
        subnetRefresh.disabled = true;
        azureSubnet.innerHTML = '<option value="">Loading Azure subnets…</option>';
        subnetStatus.textContent = 'Querying the selected Azure connection…';
        try {
            const params = new URLSearchParams();
            if (azureRegion.value) params.set('region', azureRegion.value);
            const response = await fetch(`${subnetBaseUrl}/${encodeURIComponent(selectedAccount)}/subnets?${params}`, {
                headers: {'Accept': 'application/json'},
                signal: requestController.signal,
            });
            const payload = await response.json();
            if (!response.ok) throw new Error(payload.message || 'Azure subnets could not be loaded.');
            azureSubnet.innerHTML = '<option value="">Select a subnet…</option>';
            (payload.data || []).forEach(subnet => {
                const option = document.createElement('option');
                option.value = subnet.id;
                option.textContent = subnet.label;
                option.dataset.resourceGroup = subnet.resource_group || '';
                if (subnet.id.toLowerCase() === previous.toLowerCase()) option.selected = true;
                azureSubnet.appendChild(option);
            });
            subnetStatus.textContent = payload.data?.length
                ? `${payload.data.length} available subnet${payload.data.length === 1 ? '' : 's'} loaded.`
                : 'No usable subnets were found for this Azure connection.';
        } catch (error) {
            if (error.name === 'AbortError') return;
            azureSubnet.innerHTML = '<option value="">Unable to load subnets — retry</option>';
            subnetStatus.textContent = error.message;
        } finally {
            if (subnetRequest === requestController) {
                azureSubnet.disabled = module.value !== 'azure/linux_vm';
                subnetRefresh.disabled = module.value !== 'azure/linux_vm';
                subnetRequest = null;
            }
        }
    };
    const loadGcpSubnets = async () => {
        const selectedAccount = account.value;
        if (module.value !== 'gcp/linux_vm' || !selectedAccount || account.selectedOptions[0]?.dataset.provider !== 'gcp' || !gcpRegion.value) return;
        if (gcpSubnetRequest) gcpSubnetRequest.abort();
        const requestController = new AbortController();
        gcpSubnetRequest = requestController;
        const previous = gcpSubnetwork.value || gcpSubnetwork.dataset.selected || '';
        gcpSubnetwork.disabled = true;
        gcpSubnetworkRefresh.disabled = true;
        gcpSubnetwork.innerHTML = '<option value="">Loading GCP subnetworks…</option>';
        gcpSubnetworkStatus.textContent = 'Querying the selected GCP connection…';
        try {
            const params = new URLSearchParams({region: gcpRegion.value});
            const response = await fetch(`${subnetBaseUrl}/${encodeURIComponent(selectedAccount)}/subnets?${params}`, {headers: {'Accept': 'application/json'}, signal: requestController.signal});
            const payload = await response.json();
            if (!response.ok) throw new Error(payload.message || 'GCP subnetworks could not be loaded.');
            gcpSubnetwork.innerHTML = '<option value="">Select a subnetwork…</option>';
            (payload.data || []).forEach(subnet => {
                const option = document.createElement('option');
                option.value = subnet.id;
                option.textContent = subnet.label;
                if (subnet.id.toLowerCase() === previous.toLowerCase()) option.selected = true;
                gcpSubnetwork.appendChild(option);
            });
            gcpSubnetworkStatus.textContent = payload.data?.length ? `${payload.data.length} available subnetwork${payload.data.length === 1 ? '' : 's'} loaded.` : 'No usable subnetworks were found in this region.';
        } catch (error) {
            if (error.name === 'AbortError') return;
            gcpSubnetwork.innerHTML = '<option value="">Unable to load subnetworks — retry</option>';
            gcpSubnetworkStatus.textContent = error.message;
        } finally {
            if (gcpSubnetRequest === requestController) {
                gcpSubnetwork.disabled = module.value !== 'gcp/linux_vm';
                gcpSubnetworkRefresh.disabled = module.value !== 'gcp/linux_vm';
                gcpSubnetRequest = null;
            }
        }
    };
    const loadGcpMachineTypes = async () => {
        const selectedAccount = account.value;
        if (module.value !== 'gcp/linux_vm' || !selectedAccount || account.selectedOptions[0]?.dataset.provider !== 'gcp' || !gcpRegion.value || !gcpZone.value) return;
        if (gcpMachineTypeRequest) gcpMachineTypeRequest.abort();
        const requestController = new AbortController();
        gcpMachineTypeRequest = requestController;
        const previous = gcpMachineType.value || gcpMachineType.dataset.selected || 'e2-micro';
        gcpMachineType.disabled = true;
        gcpMachineTypeRefresh.disabled = true;
        gcpMachineType.innerHTML = '<option value="">Loading approved machine types…</option>';
        gcpMachineTypeStatus.textContent = 'Checking machine types available in the selected zone…';
        try {
            const params = new URLSearchParams({region: gcpRegion.value, zone: gcpZone.value});
            const response = await fetch(`${subnetBaseUrl}/${encodeURIComponent(selectedAccount)}/machine-types?${params}`, {headers: {'Accept': 'application/json'}, signal: requestController.signal});
            const payload = await response.json();
            if (!response.ok) throw new Error(payload.message || 'GCP machine types could not be loaded.');
            gcpMachineType.innerHTML = '<option value="">Select a machine type…</option>';
            (payload.data || []).forEach(size => {
                const option = document.createElement('option');
                option.value = size.name;
                option.textContent = size.label;
                if (size.name === previous) option.selected = true;
                gcpMachineType.appendChild(option);
            });
            gcpMachineTypeStatus.textContent = payload.data?.length ? `${payload.data.length} approved machine type${payload.data.length === 1 ? '' : 's'} available.` : 'No approved machine types are available in this zone.';
        } catch (error) {
            if (error.name === 'AbortError') return;
            gcpMachineType.innerHTML = '<option value="">Unable to load machine types — retry</option>';
            gcpMachineTypeStatus.textContent = error.message;
        } finally {
            if (gcpMachineTypeRequest === requestController) {
                gcpMachineType.disabled = module.value !== 'gcp/linux_vm';
                gcpMachineTypeRefresh.disabled = module.value !== 'gcp/linux_vm';
                gcpMachineTypeRequest = null;
            }
        }
    };
    const update = () => {
        const aws = module.value === 'aws/linux_vm';
        const azure = module.value === 'azure/linux_vm';
        const gcp = module.value === 'gcp/linux_vm';
        if (!azure && subnetRequest) subnetRequest.abort();
        if (!aws && awsSubnetRequest) awsSubnetRequest.abort();
        if (!aws && awsSecurityGroupRequest) awsSecurityGroupRequest.abort();
        toggleFields(awsFields, aws, ['aws_public_ip', 'aws_environment_tag', 'aws_application_tag']);
        toggleFields(azureFields, azure, ['azure_public_ip', 'azure_environment_tag', 'azure_application_tag']);
        toggleFields(gcpFields, gcp, ['gcp_public_ip', 'gcp_environment_label', 'gcp_application_label']);
        const requiredProvider = aws ? 'aws' : (azure ? 'azure' : (gcp ? 'gcp' : null));
        if (requiredProvider && account.selectedOptions[0]?.dataset.provider && account.selectedOptions[0].dataset.provider !== requiredProvider) account.setCustomValidity(`Select an ${requiredProvider.toUpperCase()} account for this module.`);
        else account.setCustomValidity('');
        if (aws && !awsRegion.value) awsRegion.value = account.selectedOptions[0]?.dataset.region || '';
        if (aws && !keyName.value) keyName.value = account.selectedOptions[0]?.dataset.keyName || 'intelliconops-key';
        if (aws) {
            loadAwsSubnets();
            loadAwsSecurityGroups();
        }
        if (azure && !azureRegion.value) azureRegion.value = account.selectedOptions[0]?.dataset.azureRegion || '';
        if (azure && !resourceGroup.value) resourceGroup.value = account.selectedOptions[0]?.dataset.resourceGroup || '';
        if (azure) loadAzureSubnets();
        if (gcp) {
            const selected = account.selectedOptions[0]?.dataset || {};
            if (!gcpProject.value) gcpProject.value = selected.gcpProject || '';
            gcpProjectDisplay.value = gcpProject.value;
            if (!gcpRegion.value) gcpRegion.value = selected.gcpRegion || '';
            if (!gcpZone.value && gcpRegion.value) gcpZone.value = `${gcpRegion.value}-a`;
            if (!gcpServiceAccount.value) gcpServiceAccount.value = selected.gcpServiceAccount || '';
            gcpServiceAccountDisplay.value = gcpServiceAccount.value;
            loadGcpSubnets();
            loadGcpMachineTypes();
        }
    };
    module.addEventListener('change', update);
    account.addEventListener('change', () => {
        if (module.value === 'aws/linux_vm') {
            awsRegion.value = account.selectedOptions[0]?.dataset.region || '';
            keyName.value = account.selectedOptions[0]?.dataset.keyName || 'intelliconops-key';
            awsSubnet.dataset.selected = '';
            awsSecurityGroup.dataset.selected = '';
        }
        if (module.value === 'azure/linux_vm') {
            azureRegion.value = account.selectedOptions[0]?.dataset.azureRegion || '';
            resourceGroup.value = account.selectedOptions[0]?.dataset.resourceGroup || '';
            azureSubnet.dataset.selected = '';
        }
        if (module.value === 'gcp/linux_vm') {
            const selected = account.selectedOptions[0]?.dataset || {};
            gcpProject.value = selected.gcpProject || '';
            gcpProjectDisplay.value = gcpProject.value;
            gcpRegion.value = selected.gcpRegion || '';
            gcpZone.value = gcpRegion.value ? `${gcpRegion.value}-a` : '';
            gcpServiceAccount.value = selected.gcpServiceAccount || '';
            gcpServiceAccountDisplay.value = gcpServiceAccount.value;
            gcpSubnetwork.dataset.selected = '';
            gcpMachineType.dataset.selected = 'e2-micro';
        }
        update();
    });
    azureRegion.addEventListener('change', loadAzureSubnets);
    subnetRefresh.addEventListener('click', loadAzureSubnets);
    awsRegion.addEventListener('change', () => {
        loadAwsSubnets();
        loadAwsSecurityGroups();
    });
    awsSubnetRefresh.addEventListener('click', loadAwsSubnets);
    awsSecurityGroupRefresh.addEventListener('click', loadAwsSecurityGroups);
    gcpRegion.addEventListener('change', () => {
        gcpZone.value = gcpRegion.value ? `${gcpRegion.value}-a` : '';
        loadGcpSubnets();
        loadGcpMachineTypes();
    });
    gcpZone.addEventListener('change', loadGcpMachineTypes);
    gcpSubnetworkRefresh.addEventListener('click', loadGcpSubnets);
    gcpMachineTypeRefresh.addEventListener('click', loadGcpMachineTypes);
    update();
});
</script>
@endpush
