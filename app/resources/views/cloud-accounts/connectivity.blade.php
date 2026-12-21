@extends('layouts.app')
@section('title', "Connectivity — {$account->name}")
@section('content')

@php
    use App\Enums\ConnectivityMode;
    $currentMode = $account->connectivity_mode;
    $config = $account->connectivity_config;
@endphp

<div class="d-flex justify-content-between align-items-end mb-4">
    <div>
        <nav aria-label="breadcrumb">
            <ol class="breadcrumb mb-1">
                <li class="breadcrumb-item"><a href="{{ route('cloud-accounts.index') }}">Cloud accounts</a></li>
                <li class="breadcrumb-item active" aria-current="page">{{ $account->name }}</li>
            </ol>
        </nav>
        <div class="eyebrow">CONNECTIVITY</div>
        <h1 class="page-title">Private network configuration</h1>
        <p class="text-secondary mb-0">
            Configure how the IntelliconOps Python worker reaches {{ strtoupper($account->provider) }} workload VMs on their private IP addresses for SSH and Ansible automation.
        </p>
    </div>
    <a href="{{ route('cloud-accounts.edit', $account) }}" class="btn btn-outline-secondary flex-shrink-0">
        <i class="bi bi-arrow-left me-1"></i> Back to account
    </a>
</div>

<div class="card panel-card mb-4 border-info">
    <div class="card-body d-flex justify-content-between align-items-center">
        <div>
            <strong><i class="bi bi-check-circle me-1"></i>Verify credentials</strong>
            <span class="text-secondary ms-2">Test that your {{ strtoupper($account->provider) }} credentials are valid before configuring connectivity.</span>
        </div>
        <button type="button" class="btn btn-outline-info" id="verifyBtn" onclick="verifyAccount()">
            <i class="bi bi-check-circle me-1"></i><span id="verifyLabel">Verify credentials</span>
        </button>
    </div>
</div>

{{-- Setup checklist --}}
<div class="card panel-card mb-4">
    <div class="card-header">
        <h2 class="h5 mb-0"><i class="bi bi-list-check me-1"></i>Setup checklist — follow these steps in order</h2>
    </div>
    <div class="card-body">
        <div class="row g-4">
            <div class="col-md-4">
                <div class="d-flex gap-3">
                    <div class="rounded-circle bg-primary text-white d-flex align-items-center justify-content-center flex-shrink-0" style="width:32px;height:32px;font-size:14px;font-weight:600;">1</div>
                    <div>
                        <strong>Verify credentials</strong>
                        <p class="text-secondary small mb-0">Click the <em>Verify credentials</em> button above. If it fails, return to <a href="{{ route('cloud-accounts.edit', $account) }}">Edit account</a> and re-enter your Client Secret.</p>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="d-flex gap-3">
                    <div class="rounded-circle bg-primary text-white d-flex align-items-center justify-content-center flex-shrink-0" style="width:32px;height:32px;font-size:14px;font-weight:600;">2</div>
                    <div>
                        <strong>Provision SSH key</strong>
                        <p class="text-secondary small mb-0">Scroll to <em>Automation SSH access</em> below. Click <strong>Provision</strong> to generate an ed25519 keypair. The public key is installed on new VMs; the private key stays in the worker.</p>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="d-flex gap-3">
                    <div class="rounded-circle bg-primary text-white d-flex align-items-center justify-content-center flex-shrink-0" style="width:32px;height:32px;font-size:14px;font-weight:600;">3</div>
                    <div>
                        <strong>Choose mode &amp; run commands</strong>
                        <p class="text-secondary small mb-0">Select a deployment target below, fill in the fields, then click <strong>Save</strong>. Run each CLI command in order. When all succeed, click <strong>Mark as provisioned</strong>.</p>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

{{-- Mode selection --}}
<div class="card panel-card mb-4">
    <div class="card-header">
        <h2 class="h5 mb-0">Deployment target</h2>
    </div>
    <div class="card-body p-4">
        <form method="post" action="{{ route('cloud-accounts.connectivity.update', $account) }}" id="connectivityForm">
            @csrf
            @method('PUT')

            <div class="row g-4">
                @foreach($modes as $mode)
                <div class="col-lg-6">
                    <div class="card h-100 {{ $currentMode === $mode ? 'border-primary' : '' }}">
                        <div class="card-body">
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="connectivity_mode"
                                       id="mode_{{ $mode->value }}" value="{{ $mode->value }}"
                                       {{ $currentMode === $mode ? 'checked' : '' }}>
                                <label class="form-check-label fw-semibold d-block" for="mode_{{ $mode->value }}">
                                    {{ $mode->label() }}
                                </label>
                            </div>
                            <p class="text-secondary small mt-2 mb-2">{{ $mode->description() }}</p>

                            @if($mode === ConnectivityMode::None)
                                <div class="d-flex flex-wrap gap-1 mt-2">
                                    <span class="badge bg-secondary">Free</span>
                                    <span class="badge bg-secondary">No setup</span>
                                </div>
                            @elseif($mode === ConnectivityMode::DigitalOcean)
                                <div class="d-flex flex-wrap gap-1 mt-2">
                                    <span class="badge bg-success">WSL, DO, any Linux</span>
                                    <span class="badge bg-secondary">~$5/mo</span>
                                    <span class="badge bg-success">~2 min setup</span>
                                </div>
                                <div class="mt-2 small text-secondary">
                                    <i class="bi bi-check-circle me-1"></i>
                                    Open-source WireGuard — no account or subscription needed. An Azure B1s VM acts as the router. Same config works from WSL or a DO droplet.
                                </div>
                            @elseif($mode === ConnectivityMode::AwsVpc)
                                <div class="d-flex flex-wrap gap-1 mt-2">
                                    <span class="badge bg-warning text-dark">WSL, any Linux</span>
                                    <span class="badge bg-secondary">~$3/mo router</span>
                                    <span class="badge bg-success">~2 min setup</span>
                                </div>
                                <div class="mt-2 small text-secondary">
                                    <i class="bi bi-check-circle me-1"></i>
                                    Open-source WireGuard on an EC2 t4g.nano (~$3/mo) inside your AWS VPC. NAT Gateway adds ~$32/mo for private subnet outbound access. Uses your existing AWS CLI profile.
                                </div>
                            @elseif($mode === ConnectivityMode::GcpVpc)
                                <div class="d-flex flex-wrap gap-1 mt-2">
                                    <span class="badge bg-warning text-dark">Worker container</span>
                                    <span class="badge bg-secondary">~$7/mo router</span>
                                    <span class="badge bg-success">~2 min setup</span>
                                </div>
                                <div class="mt-2 small text-secondary">
                                    <i class="bi bi-check-circle me-1"></i>
                                    Open-source WireGuard on a Compute Engine e2-micro (~$7/mo) inside your GCP VPC. Uses your existing gcloud CLI credentials. No NAT Gateway needed — private Google access handles updates.
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
                @endforeach
            </div>

            {{-- Mode-specific configuration fields --}}
            <div id="modeConfig" class="mt-4 {{ $currentMode === ConnectivityMode::None ? 'd-none' : '' }}">
                <h3 class="h5 mb-3">Configuration</h3>

                {{-- Azure-specific common fields --}}
                @if($account->provider === 'azure')
                <div>
                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label class="form-label">Azure region</label>
                            <input class="form-control" name="config[location]" value="{{ $config['location'] ?? 'uksouth' }}">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">VNet resource group</label>
                            <input class="form-control" name="config[vnet_resource_group]" value="{{ $config['vnet_resource_group'] ?? 'NetworkWatcherRG' }}">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">VNet name</label>
                            <input class="form-control" name="config[vnet_name]" value="{{ $config['vnet_name'] ?? 'intelliconops-network1' }}">
                        </div>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label">VNet address space</label>
                            <input class="form-control" name="config[vnet_address_space]" value="{{ $config['vnet_address_space'] ?? '10.0.0.0/16' }}">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Workload subnet prefix <span class="text-danger">*</span></label>
                            <input class="form-control" name="config[workload_subnet_prefix]" value="{{ $config['workload_subnet_prefix'] ?? '10.0.0.0/24' }}">
                            <div class="form-text">The subnet where workload VMs are created.</div>
                        </div>
                    </div>
                </div>
                @endif

                {{-- AWS-specific common fields --}}
                @if($account->provider === 'aws')
                <div>
                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label class="form-label">AWS region <span class="text-danger">*</span></label>
                            <input class="form-control" name="config[aws_region]" value="{{ $config['aws_region'] ?? 'eu-west-2' }}">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">VPC CIDR</label>
                            <input class="form-control" name="config[vpc_cidr]" value="{{ $config['vpc_cidr'] ?? '10.1.0.0/16' }}">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">EC2 key pair name <span class="text-danger">*</span></label>
                            <input class="form-control" name="config[key_name]" value="{{ $config['key_name'] ?? '' }}" placeholder="e.g. intelliconops-key">
                            <div class="form-text">Create in EC2 → Key Pairs first. Required for initial router SSH access.</div>
                        </div>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label class="form-label">Public subnet CIDR</label>
                            <input class="form-control" name="config[public_subnet_cidr]" value="{{ $config['public_subnet_cidr'] ?? '10.1.0.0/24' }}">
                            <div class="form-text">Where the WireGuard router EC2 instance lives.</div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Workload subnet CIDR <span class="text-danger">*</span></label>
                            <input class="form-control" name="config[private_subnet_cidr]" value="{{ $config['private_subnet_cidr'] ?? '10.1.1.0/24' }}">
                            <div class="form-text">Private subnet where workload VMs are created.</div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Your host public IP <span class="text-secondary">(optional)</span></label>
                            <input class="form-control font-monospace" name="config[host_public_ip]" value="{{ $config['host_public_ip'] ?? '' }}" placeholder="e.g. 192.0.2.10">
                            <div class="form-text">Lock security group to your IP. Leave empty to allow WireGuard from anywhere.</div>
                        </div>
                    </div>
                </div>
                @endif

                {{-- Azure WireGuard fields --}}
                @if($account->provider === 'azure')
                <div>
                    <div class="alert alert-info small">
                        <i class="bi bi-info-circle me-1"></i>
                        WireGuard is open-source — no account or subscription needed. An encrypted tunnel connects your host to a lightweight Azure router VM (~$5/mo). Setup takes ~2 minutes.
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">Your host public IP <span class="text-secondary">(optional)</span></label>
                            <input class="form-control font-monospace" name="config[do_public_ip]" value="{{ $config['do_public_ip'] ?? '' }}" placeholder="e.g. 192.0.2.10">
                            <div class="form-text">Only needed for defense-in-depth NSG locking.</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">WireGuard tunnel subnet</label>
                            <input class="form-control" name="config[wg_tunnel_subnet]" value="{{ $config['wg_tunnel_subnet'] ?? '10.99.0.0/24' }}">
                            <div class="form-text">Private subnet for the tunnel endpoints only.</div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">WireGuard listen port</label>
                            <input class="form-control" name="config[wg_listen_port]" value="{{ $config['wg_listen_port'] ?? '51820' }}">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Router VM size</label>
                            <select class="form-select" name="config[azure_router_vm_size]">
                                <option value="Standard_D2s_v5" {{ ($config['azure_router_vm_size'] ?? 'Standard_D2s_v5') === 'Standard_D2s_v5' ? 'selected' : '' }}>Standard_D2s_v5 (2 vCPU, fallback default)</option>
                                <option value="Standard_D2as_v4" {{ ($config['azure_router_vm_size'] ?? '') === 'Standard_D2as_v4' ? 'selected' : '' }}>Standard_D2as_v4 (2 vCPU)</option>
                                <option value="Standard_D2_v3" {{ ($config['azure_router_vm_size'] ?? '') === 'Standard_D2_v3' ? 'selected' : '' }}>Standard_D2_v3 (2 vCPU)</option>
                            </select>
                            <div class="form-text">Step 9 auto-detects quota and overrides this with a size that will deploy.</div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Router VM private IP</label>
                            <input class="form-control" name="config[azure_router_private_ip]" value="{{ $config['azure_router_private_ip'] ?? '10.0.0.100' }}">
                            <div class="form-text">Static IP in the workload subnet.</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Router VM name</label>
                            <input class="form-control" name="config[router_vm_name]" value="{{ $config['router_vm_name'] ?? 'intelliconops-wg-router' }}">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">NSG name</label>
                            <input class="form-control" name="config[nsg_name]" value="{{ $config['nsg_name'] ?? 'intelliconops-workload-nsg' }}">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Workload NAT Gateway name</label>
                            <input class="form-control" name="config[nat_gateway_name]" value="{{ $config['nat_gateway_name'] ?? 'intelliconops-workload-nat' }}">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">NAT public IP name</label>
                            <input class="form-control" name="config[nat_public_ip_name]" value="{{ $config['nat_public_ip_name'] ?? 'intelliconops-workload-nat-pip' }}">
                        </div>
                    </div>
                </div>
                @endif

                {{-- AWS WireGuard fields --}}
                @if($account->provider === 'aws')
                <div>
                    <div class="alert alert-info small">
                        <i class="bi bi-info-circle me-1"></i>
                        WireGuard is open-source. An EC2 t4g.nano (~$3/mo) acts as the router in a public subnet, bridging your host to private workload subnets over an encrypted tunnel.
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">WireGuard tunnel subnet</label>
                            <input class="form-control" name="config[wg_tunnel_subnet]" value="{{ $config['wg_tunnel_subnet'] ?? '10.99.0.0/24' }}">
                            <div class="form-text">Private subnet for tunnel endpoints only. Must not overlap with VPC CIDR.</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">WireGuard listen port</label>
                            <input class="form-control" name="config[wg_listen_port]" value="{{ $config['wg_listen_port'] ?? '51820' }}">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Router EC2 instance type</label>
                            <select class="form-select" name="config[router_instance_type]">
                                <option value="t4g.nano" {{ ($config['router_instance_type'] ?? 't4g.nano') === 't4g.nano' ? 'selected' : '' }}>t4g.nano (~$3/mo)</option>
                                <option value="t3.nano" {{ ($config['router_instance_type'] ?? '') === 't3.nano' ? 'selected' : '' }}>t3.nano (~$4/mo)</option>
                                <option value="t3.micro" {{ ($config['router_instance_type'] ?? '') === 't3.micro' ? 'selected' : '' }}>t3.micro (~$8/mo)</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Router private IP</label>
                            <input class="form-control" name="config[router_private_ip]" value="{{ $config['router_private_ip'] ?? '10.0.0.10' }}">
                            <div class="form-text">Static IP in the public subnet.</div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Router instance name</label>
                            <input class="form-control" name="config[router_instance_name]" value="{{ $config['router_instance_name'] ?? 'intelliconops-wg-router' }}">
                        </div>
                    </div>
                </div>
                @endif

                {{-- GCP WireGuard fields --}}
                @if($account->provider === 'gcp')
                <div>
                    <div class="alert alert-info small">
                        <i class="bi bi-info-circle me-1"></i>
                        WireGuard is open-source. An e2-micro Compute Engine VM (~$7/mo) acts as the router, bridging the worker to GCP workload VMs over an encrypted tunnel.
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-md-6">
                            <label class="form-label">GCP region <span class="text-danger">*</span></label>
                            <input class="form-control" name="config[gcp_region]" value="{{ $config['gcp_region'] ?? 'europe-west2' }}">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Subnet CIDR <span class="text-danger">*</span></label>
                            <input class="form-control" name="config[gcp_subnet_cidr]" value="{{ $config['gcp_subnet_cidr'] ?? '10.154.0.0/20' }}">
                            <div class="form-text">Where the router and workload VMs are placed.</div>
                        </div>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-md-4">
                            <label class="form-label">VPC network name</label>
                            <input class="form-control" name="config[gcp_network_name]" value="{{ $config['gcp_network_name'] ?? 'intelliconops-vpc' }}">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Subnet name</label>
                            <input class="form-control" name="config[gcp_subnet_name]" value="{{ $config['gcp_subnet_name'] ?? 'intelliconops-subnet' }}">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Firewall rule name</label>
                            <input class="form-control" name="config[fw_rule_name]" value="{{ $config['fw_rule_name'] ?? 'intelliconops-wg-fw' }}">
                        </div>
                    </div>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label">WireGuard tunnel subnet</label>
                            <input class="form-control" name="config[wg_tunnel_subnet]" value="{{ $config['wg_tunnel_subnet'] ?? '10.99.2.0/24' }}">
                            <div class="form-text">Must be unique — 10.99.0.0/24 (Azure) and 10.99.1.0/24 (AWS) are already in use.</div>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">WireGuard listen port</label>
                            <input class="form-control" name="config[wg_listen_port]" value="{{ $config['wg_listen_port'] ?? '51820' }}">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Router machine type</label>
                            <select class="form-select" name="config[gcp_router_machine_type]">
                                <option value="e2-micro" {{ ($config['gcp_router_machine_type'] ?? 'e2-micro') === 'e2-micro' ? 'selected' : '' }}>e2-micro (~$7/mo)</option>
                                <option value="e2-small" {{ ($config['gcp_router_machine_type'] ?? '') === 'e2-small' ? 'selected' : '' }}>e2-small (~$14/mo)</option>
                            </select>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Router private IP</label>
                            <input class="form-control" name="config[router_private_ip]" value="{{ $config['router_private_ip'] ?? '10.154.0.10' }}">
                            <div class="form-text">Static IP in the workload subnet.</div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Router VM name</label>
                            <input class="form-control" name="config[router_vm_name]" value="{{ $config['router_vm_name'] ?? 'intelliconops-wg-router' }}">
                        </div>
                    </div>
                </div>
                @endif
            </div>

            <div class="mt-4 text-end">
                <button type="submit" class="btn btn-primary">
                    <i class="bi bi-save me-1"></i> Save connectivity configuration
                </button>
            </div>
        </form>
    </div>
</div>

{{-- Worker-owned SSH key used for VM provisioning and Ansible --}}
<div class="card panel-card mb-4 {{ $automationSshKey['configured'] ? 'border-success' : 'border-warning' }}">
    <div class="card-header d-flex justify-content-between align-items-center">
        <div>
            <h2 class="h5 mb-1">Automation SSH access</h2>
            <p class="text-secondary small mb-0">The public key is installed on new {{ strtoupper($account->provider) }} VMs; the private key remains in the worker's persistent volume.</p>
        </div>
        <span class="badge {{ $automationSshKey['configured'] ? 'bg-success' : 'bg-warning text-dark' }}">
            {{ $automationSshKey['configured'] ? 'Ready' : 'Not provisioned' }}
        </span>
    </div>
    <div class="card-body p-4 d-flex justify-content-between align-items-center gap-3">
        <div>
            <div>{{ $automationSshKey['message'] }}</div>
            @if($automationSshKey['fingerprint'])
                <div class="text-secondary small mt-1">Fingerprint: <code>{{ $automationSshKey['fingerprint'] }}</code></div>
            @endif
        </div>
        @if(!$automationSshKey['configured'])
            <form method="post" action="{{ route('cloud-accounts.connectivity.automation-ssh-key', $account) }}">
                @csrf
                <button type="submit" class="btn btn-primary text-nowrap">
                    <i class="bi bi-key me-1"></i> Provision automation SSH key
                </button>
            </form>
        @endif
    </div>
</div>

{{-- Provisioning plan (only when a mode is selected and config saved) --}}
@if($plan && $currentMode !== ConnectivityMode::None)
<div class="card panel-card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <div>
            <h2 class="h5 mb-1">Provisioning plan</h2>
            <p class="text-secondary small mb-0">
                {{ $isProvisioned ? 'Resources are provisioned. Review or re-run the steps below.' : 'Run these commands in order. When all CLI steps succeed, connectivity will be marked as provisioned automatically.' }}
            </p>
        </div>
        @if($isProvisioned)
            <span class="badge bg-success"><i class="bi bi-check-circle me-1"></i> Provisioned</span>
        @endif
    </div>
    <div class="card-body p-4">
        @if(!empty($plan['warnings']))
        <div class="alert alert-warning small mb-4">
            <i class="bi bi-exclamation-triangle me-1"></i>
            @foreach($plan['warnings'] as $warning)
                {{ $warning }}<br>
            @endforeach
        </div>
        @endif

        @if(!empty($plan['commands']))
        <h3 class="h6 mb-3">{{ match($account->provider) { 'aws' => 'AWS CLI', 'gcp' => 'GCP CLI (gcloud)', default => 'Azure CLI' } }} commands</h3>
        <p class="text-secondary small mb-3">
            @if($account->provider === 'aws')
                Run these commands in order. You must have the AWS CLI installed and authenticated with the <code>intelliconops</code> profile. All commands include <code>--profile intelliconops</code>.
            @elseif($account->provider === 'gcp')
                Run these commands in order. The worker runs them via <code>gcloud</code> with your service account. Each command is idempotent — safe to re-run.
            @else
                Run these commands in order. You must have the Azure CLI installed and be logged in with an account that has Contributor access on the target subscription.
            @endif
        </p>

        <div class="accordion" id="commandsAccordion">
            @foreach($plan['commands'] as $cmd)
            <div class="accordion-item">
                <h2 class="accordion-header">
                    <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#cmd{{ $cmd['step'] }}">
                        <span class="badge bg-primary me-2">Step {{ $cmd['step'] }}</span>
                        {{ $cmd['label'] }}
                    </button>
                </h2>
                <div id="cmd{{ $cmd['step'] }}" class="accordion-collapse collapse" data-bs-parent="#commandsAccordion">
                    <div class="accordion-body">
                        <p class="text-secondary small">{{ $cmd['description'] }}</p>
                        <div class="bg-light border rounded p-3">
                            <code class="d-block user-select-all text-dark text-break" style="font-size: 0.85rem;">{{ $cmd['command'] }}</code>
                        </div>
                        <div class="d-flex gap-1 mt-2">
                            <button type="button" class="btn btn-sm btn-outline-secondary copy-btn"
                                    data-command="{{ base64_encode($cmd['command']) }}" title="Copy to clipboard">
                                <i class="bi bi-clipboard me-1"></i> Copy
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-primary run-btn"
                                    data-step="{{ $cmd['step'] }}"
                                    data-command="{{ base64_encode($cmd['command']) }}"
                                    data-label="{{ $cmd['label'] }}"
                                    title="Run command">
                                <i class="bi bi-play-fill me-1"></i> Run
                            </button>
                        </div>
                        <div class="cmd-output mt-2 d-none" id="output-step-{{ $cmd['step'] }}">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <small class="fw-semibold">Output</small>
                                <span class="badge bg-secondary cmd-exit-code"></span>
                            </div>
                            <pre class="bg-dark text-light p-2 rounded small mb-0 cmd-stdout" style="max-height: 300px; overflow-y: auto;"></pre>
                            <pre class="bg-danger bg-opacity-10 text-danger p-2 rounded small mb-0 mt-1 cmd-stderr d-none" style="max-height: 150px; overflow-y: auto;"></pre>
                        </div>
                    </div>
                </div>
            </div>
            @endforeach
        </div>
        @endif

        @if(!empty($plan['manual_steps']))
        <div id="manualStepsSection" class="mt-4">
            <h3 class="h6 mb-2">Manual steps</h3>

            <div id="manualStepsGate" class="alert alert-warning small mb-3">
                <i class="bi bi-exclamation-triangle me-1"></i>
                <strong>Complete all CLI steps above first.</strong> These steps require actions in the {{ strtoupper($account->provider) }} console or on your local machine. They will unlock once every step above shows <span class="badge bg-success">OK</span>.
            </div>

            <ol class="list-group list-group-numbered">
                @foreach($plan['manual_steps'] as $step)
                <li class="list-group-item d-flex align-items-start gap-3">
                    <div class="ms-2 flex-grow-1">
                        <strong>{{ $step['label'] }}</strong>
                        <p class="text-secondary small mb-2">{{ $step['description'] }}</p>
                    </div>
                    @if($currentMode === ConnectivityMode::DigitalOcean)
                        <span class="text-secondary small flex-shrink-0">See AZURE_NET.md §14 for detailed instructions</span>
                    @elseif($currentMode === ConnectivityMode::AwsVpc)
                        <span class="text-secondary small flex-shrink-0">Run locally — AWS CLI with --profile intelliconops</span>
                    @elseif($currentMode === ConnectivityMode::GcpVpc)
                        <span class="text-secondary small flex-shrink-0">Run manually — gcloud with service account</span>
                    @endif
                </li>
                @endforeach
            </ol>

            <div id="manualDoneBtn" class="mt-3 text-end d-none">
                <button type="button" class="btn btn-sm btn-outline-success" id="markManualDoneBtn">
                    <i class="bi bi-check-lg me-1"></i> I've completed all manual steps — mark provisioned
                </button>
            </div>
        </div>
        @endif

        {{-- Verification commands (run after manual steps to confirm tunnel is working) --}}
        @if(!empty($plan['verify_commands']))
        <div class="mt-4">
            <h3 class="h6 mb-2">Tunnel verification</h3>
            <p class="text-secondary small mb-3">Run these after completing the manual steps above. All must show <span class="badge bg-success">OK</span> before the tunnel is confirmed working.</p>
            <div class="accordion" id="verifyAccordion">
                @foreach($plan['verify_commands'] as $cmd)
                <div class="accordion-item border-success">
                    <h2 class="accordion-header">
                        <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#vcmd{{ $cmd['step'] }}">
                            <span class="badge bg-success me-2">Step {{ $cmd['step'] }}</span>
                            {{ $cmd['label'] }}
                        </button>
                    </h2>
                    <div id="vcmd{{ $cmd['step'] }}" class="accordion-collapse collapse" data-bs-parent="#verifyAccordion">
                        <div class="accordion-body">
                            <p class="text-secondary small">{{ $cmd['description'] }}</p>
                            <div class="bg-light border rounded p-3">
                                <code class="d-block user-select-all text-dark text-break" style="font-size: 0.85rem;">{{ $cmd['command'] }}</code>
                            </div>
                            <div class="d-flex gap-1 mt-2">
                                <button type="button" class="btn btn-sm btn-outline-secondary copy-btn"
                                        data-command="{{ base64_encode($cmd['command']) }}" title="Copy to clipboard">
                                    <i class="bi bi-clipboard me-1"></i> Copy
                                </button>
                                <button type="button" class="btn btn-sm btn-outline-success run-btn"
                                        data-step="{{ $cmd['step'] }}"
                                        data-command="{{ base64_encode($cmd['command']) }}"
                                        data-label="{{ $cmd['label'] }}"
                                        title="Run verification">
                                    <i class="bi bi-play-fill me-1"></i> Run
                                </button>
                            </div>
                            <div class="cmd-output mt-2 d-none" id="output-step-{{ $cmd['step'] }}">
                                <div class="d-flex justify-content-between align-items-center mb-1">
                                    <small class="fw-semibold">Output</small>
                                    <span class="badge bg-secondary cmd-exit-code"></span>
                                </div>
                                <pre class="bg-dark text-light p-2 rounded small mb-0 cmd-stdout" style="max-height: 300px; overflow-y: auto;"></pre>
                                <pre class="bg-danger bg-opacity-10 text-danger p-2 rounded small mb-0 mt-1 cmd-stderr d-none" style="max-height: 150px; overflow-y: auto;"></pre>
                            </div>
                        </div>
                    </div>
                </div>
                @endforeach
            </div>
        </div>
        @endif
    </div>
    @if(!$isProvisioned)
    <div class="card-footer bg-white d-flex justify-content-between align-items-center">
        <div class="text-secondary small">
            <i class="bi bi-info-circle me-1"></i>
            When every CLI step has returned <strong>Success</strong>, click below — or it will happen automatically after the last step.
        </div>
        <form method="post" action="{{ route('cloud-accounts.connectivity.provision', $account) }}" id="provisionForm">
            @csrf
            <button type="submit" class="btn btn-success" id="provisionBtn">
                <i class="bi bi-check-lg me-1"></i> Mark as provisioned
            </button>
        </form>
    </div>
    @endif
</div>
@endif

{{-- Status panel --}}
<div class="card panel-card" id="statusPanel">
    <div class="card-header">
        <h2 class="h5 mb-0">Current status</h2>
    </div>
    <div class="card-body p-4">
        <dl class="row mb-0">
            <dt class="col-sm-3">Mode</dt>
            <dd class="col-sm-9">
                <span class="badge {{ $currentMode === ConnectivityMode::None ? 'bg-secondary' : 'bg-success' }}">
                    {{ $currentMode->label() }}
                </span>
            </dd>

            <dt class="col-sm-3">Provisioning status</dt>
            <dd class="col-sm-9">
                @if($isProvisioned)
                    <span class="text-success"><i class="bi bi-check-circle me-1"></i>Provisioned</span>
                    @php $state = $account->connectivity_state; @endphp
                    @if(!empty($state['provisioned_at']))
                        <span class="text-secondary small ms-2">on {{ \Carbon\Carbon::parse($state['provisioned_at'])->format('j M Y, H:i') }}</span>
                    @endif
                @else
                    <span class="text-warning"><i class="bi bi-exclamation-circle me-1"></i>Not provisioned</span>
                @endif
            </dd>

            <dt class="col-sm-3">Status message</dt>
            <dd class="col-sm-9 text-secondary">{{ $status['message'] }}</dd>
        </dl>
    </div>
</div>

{{-- Worker WireGuard health and stale-route recovery --}}
@if(in_array($currentMode, [ConnectivityMode::DigitalOcean, ConnectivityMode::AwsVpc, ConnectivityMode::GcpVpc], true))
@php
    $tunnelHasConfig = !empty($account->connectivity_state['host_wg_config']);
    $tunnelStale = $tunnelDiagnostics['stale_interfaces'] ?? [];
    $tunnelHealthy = (bool) ($tunnelDiagnostics['healthy'] ?? false);
    $tunnelActive = (bool) ($tunnelDiagnostics['active'] ?? false);
@endphp
<div class="card panel-card mt-4 {{ $tunnelHealthy ? 'border-success' : ($tunnelHasConfig ? 'border-warning' : '') }}" id="tunnelHealthPanel">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div>
            <h2 class="h5 mb-0"><i class="bi bi-shield-lock me-1"></i>Tunnel health</h2>
            <p class="text-secondary small mb-0">Compares the saved tunnel with the interfaces and routes currently active in the Python worker.</p>
        </div>
        <span class="badge {{ $tunnelHealthy ? 'bg-success' : ($tunnelActive ? 'bg-warning text-dark' : 'bg-secondary') }}">
            @if($tunnelHealthy)
                <i class="bi bi-check-circle me-1"></i>Healthy
            @elseif($tunnelActive)
                <i class="bi bi-exclamation-triangle me-1"></i>No recent handshake
            @else
                <i class="bi bi-plug me-1"></i>Inactive
            @endif
        </span>
    </div>
    <div class="card-body p-4">
        <div class="alert {{ $tunnelHealthy ? 'alert-success' : ($tunnelStale !== [] ? 'alert-warning' : 'alert-light border') }} small">
            <i class="bi bi-{{ $tunnelHealthy ? 'check-circle' : 'info-circle' }} me-1"></i>{{ $tunnelDiagnostics['message'] }}
        </div>
        <dl class="row small mb-0">
            <dt class="col-md-3">Expected interface</dt>
            <dd class="col-md-9"><code>{{ $tunnelDiagnostics['expected_interface'] ?? 'Not captured' }}</code></dd>
            <dt class="col-md-3">Saved endpoint</dt>
            <dd class="col-md-9"><code>{{ $tunnelDiagnostics['expected_endpoint'] ?? 'Not captured' }}</code></dd>
            <dt class="col-md-3">Worker interface</dt>
            <dd class="col-md-9"><code>{{ $tunnelDiagnostics['active_interface'] ?? 'Not active' }}</code></dd>
            <dt class="col-md-3">Last handshake</dt>
            <dd class="col-md-9">
                @if(($tunnelDiagnostics['handshake_seconds'] ?? null) !== null)
                    {{ $tunnelDiagnostics['handshake_seconds'] }} seconds ago
                @else
                    Never observed
                @endif
            </dd>
        </dl>

        @if($tunnelStale !== [])
            <div class="border rounded p-3 mt-3 bg-warning bg-opacity-10">
                <div class="fw-semibold mb-2"><i class="bi bi-signpost-split me-1"></i>Conflicting stale interface{{ count($tunnelStale) === 1 ? '' : 's' }}</div>
                @foreach($tunnelStale as $stale)
                    <div class="small mb-1">
                        <code>{{ $stale['interface'] }}</code>
                        @if(!empty($stale['endpoint']))→ <code>{{ $stale['endpoint'] }}</code>@endif
                        <span class="text-secondary">claims {{ implode(', ', $stale['allowed_ips'] ?? []) }}</span>
                    </div>
                @endforeach
                <p class="small text-secondary mt-2 mb-3">A stale interface can make verification time out even when the replacement AWS router is running. Recovery removes only the listed stale worker configurations, then activates the saved interface above.</p>
                <form method="post" action="{{ route('cloud-accounts.connectivity.recover', $account) }}" onsubmit="return confirm('Retire the listed stale worker tunnel interfaces and activate {{ $tunnelDiagnostics['expected_interface'] ?? 'the saved tunnel' }}?')">
                    @csrf
                    <button class="btn btn-warning btn-sm"><i class="bi bi-wrench-adjustable me-1"></i>Retire stale interface{{ count($tunnelStale) === 1 ? '' : 's' }} and activate saved tunnel</button>
                </form>
            </div>
        @elseif($tunnelHasConfig && !$tunnelHealthy)
            <form method="post" action="{{ route('cloud-accounts.connectivity.recover', $account) }}" class="mt-3">
                @csrf
                <button class="btn btn-outline-primary btn-sm"><i class="bi bi-plug me-1"></i>Activate saved tunnel</button>
            </form>
        @endif

        @if($tunnelHasConfig)
            <p class="small text-secondary mt-3 mb-0"><i class="bi bi-arrow-repeat me-1"></i>After recovery, rerun the three Tunnel verification steps above to confirm router reachability, workload routing and a recent handshake.</p>
        @endif
    </div>
</div>
@endif

{{-- Workload NAT toggle (only when provisioned) --}}
@if($isProvisioned && $currentMode !== ConnectivityMode::None)
@php
    $natEnabled = $config['workload_nat_enabled'] ?? false;
    $natWorkloadSubnet = match($account->provider) {
        'azure' => $config['workload_subnet_prefix'] ?? '10.0.0.0/24',
        'aws' => $config['private_subnet_cidr'] ?? '10.1.1.0/24',
        'gcp' => $config['gcp_subnet_cidr'] ?? '10.154.0.0/20',
        default => '0.0.0.0/0',
    };
    $natAlternative = match($account->provider) {
        'azure' => 'Azure NAT Gateway (~$32/mo + data)',
        'aws' => 'AWS NAT Gateway (~$32/mo + data)',
        'gcp' => 'Cloud NAT (~$0.0014/hour + data)',
        default => 'a cloud NAT Gateway',
    };
@endphp
<div class="card panel-card mt-4" id="natToggleCard">
    <div class="card-header d-flex justify-content-between align-items-center">
        <div>
            <h2 class="h5 mb-0"><i class="bi bi-diagram-3 me-1"></i>Workload internet access</h2>
            <p class="text-secondary small mb-0">Allow private workload VMs to reach the internet for package updates via the WireGuard router.</p>
        </div>
        <span class="badge bg-secondary" id="natStatusBadge">Checking…</span>
    </div>
    <div class="card-body p-4">
        <div class="row align-items-center">
            <div class="col">
                <div class="form-check form-switch">
                    <input class="form-check-input" type="checkbox" role="switch"
                           id="natToggle" {{ $natEnabled ? 'checked' : '' }}
                           onchange="toggleWorkloadNat(this.checked)">
                    <label class="form-check-label" for="natToggle">
                        <strong>Route {{ $natWorkloadSubnet }} through the WireGuard router</strong>
                    </label>
                </div>
                <p class="text-secondary small mt-2 mb-0">
                    <i class="bi bi-info-circle me-1"></i>
                    When enabled, the router VM applies <strong>iptables MASQUERADE</strong> for the workload subnet
                    and updates cloud route tables so VMs can reach Ubuntu repositories and other internet hosts.
                    The router VM is already running — no extra cost.
                </p>
                <p class="text-secondary small mt-1 mb-0">
                    <i class="bi bi-lightbulb me-1"></i>
                    <strong>Alternative:</strong> deploy {{ $natAlternative }} for a dedicated,
                    higher-throughput solution. Use this toggle for development and low-traffic workloads.
                </p>
                <p class="text-secondary small mt-1 mb-0">
                    <i class="bi bi-shield-check me-1"></i>
                    <strong>Security:</strong> outbound only. Workload VMs remain unreachable from the internet.
                    All traffic is SNAT'd behind the router's IP. Disable when not needed to restore full isolation.
                </p>
            </div>
        </div>
        <div id="natResult" class="mt-3 d-none"></div>
    </div>
</div>

@push('scripts')
<script>
(function() {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    const natToggle = document.getElementById('natToggle');
    const natStatusBadge = document.getElementById('natStatusBadge');
    const natResult = document.getElementById('natResult');
    const toggleUrl = '{{ route('cloud-accounts.connectivity.workload-nat', $account) }}';
    const statusUrl = '{{ route('cloud-accounts.connectivity.workload-nat.status', $account) }}';

    // Poll status on load
    function refreshNatStatus() {
        natStatusBadge.textContent = 'Checking…';
        natStatusBadge.className = 'badge bg-secondary';
        fetch(statusUrl, {headers:{Accept:'application/json'}})
            .then(r => r.json())
            .then(data => {
                if (data.enabled) {
                    natStatusBadge.textContent = 'Active';
                    natStatusBadge.className = 'badge bg-success';
                    natToggle.checked = true;
                } else {
                    natStatusBadge.textContent = 'Inactive';
                    natStatusBadge.className = 'badge bg-secondary';
                    natToggle.checked = false;
                }
            })
            .catch(() => {
                natStatusBadge.textContent = 'Unavailable';
                natStatusBadge.className = 'badge bg-warning text-dark';
            });
    }
    refreshNatStatus();

    window.toggleWorkloadNat = function(enabled) {
        natToggle.disabled = true;
        natStatusBadge.textContent = enabled ? 'Enabling…' : 'Disabling…';
        natStatusBadge.className = 'badge bg-info';
        natResult.classList.add('d-none');

        fetch(toggleUrl, {
            method: 'POST',
            headers: {'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':csrf},
            body: JSON.stringify({enabled: enabled})
        })
        .then(r => r.json())
        .then(data => {
            natResult.classList.remove('d-none');
            if (data.success) {
                natStatusBadge.textContent = enabled ? 'Active' : 'Inactive';
                natStatusBadge.className = 'badge ' + (enabled ? 'bg-success' : 'bg-secondary');
                natResult.innerHTML = '<div class="alert alert-success small mb-0"><i class="bi bi-check-circle me-1"></i>' + data.message + '</div>';
            } else {
                natStatusBadge.textContent = 'Error';
                natStatusBadge.className = 'badge bg-danger';
                natResult.innerHTML = '<div class="alert alert-danger small mb-0"><i class="bi bi-exclamation-triangle me-1"></i>' + (data.message || data.error || 'Toggle failed.') + '</div>';
                // Revert toggle
                natToggle.checked = !enabled;
            }
        })
        .catch(err => {
            natResult.classList.remove('d-none');
            natStatusBadge.textContent = 'Error';
            natStatusBadge.className = 'badge bg-danger';
            natResult.innerHTML = '<div class="alert alert-danger small mb-0"><i class="bi bi-exclamation-triangle me-1"></i>Request failed: ' + err.message + '</div>';
            natToggle.checked = !enabled;
        })
        .finally(() => {
            natToggle.disabled = false;
        });
    };
})();
</script>
@endpush
@endif

{{-- Teardown (only when provisioned) --}}
@if($isProvisioned && $teardownPlan && !empty($teardownPlan['commands']))
<div class="card panel-card mt-4 border-danger">
    <div class="card-header bg-danger bg-opacity-10 d-flex justify-content-between align-items-center">
        <div>
            <h2 class="h5 mb-1 text-danger">Teardown</h2>
            <p class="text-secondary small mb-0">Destroy provisioned {{ strtoupper($account->provider) }} resources. Run in order — top to bottom.</p>
        </div>
        @if($currentMode === ConnectivityMode::AwsVpc)
            <span class="badge bg-danger-subtle text-danger-emphasis">Use guarded CLI teardown</span>
        @else
            <form method="post" action="{{ route('cloud-accounts.connectivity.teardown', $account) }}" id="teardownForm">
                @csrf
                <button type="submit" class="btn btn-outline-danger" id="teardownBtn">
                    <i class="bi bi-trash me-1"></i> Reset provisioning state
                </button>
            </form>
        @endif
    </div>
    <div class="card-body p-4">
        @if(!empty($teardownPlan['warnings']))
        <div class="alert alert-danger small mb-4">
            <i class="bi bi-exclamation-triangle me-1"></i>
            @foreach($teardownPlan['warnings'] as $warning)
                {{ $warning }}<br>
            @endforeach
        </div>
        @endif

        <h3 class="h6 mb-3">Teardown commands</h3>
        @if($currentMode === ConnectivityMode::AwsVpc)
            <p class="text-secondary small mb-3">
                Recommended: run <code>php artisan connectivity:aws-demo destroy --account={{ $account->id }} --yes</code>
                inside the application container. It executes these commands in order and clears saved tunnel state only after every step succeeds.
            </p>
        @else
            <p class="text-secondary small mb-3">Copy and run these commands in order from top to bottom.</p>
        @endif

        <div class="accordion" id="teardownAccordion">
            @foreach($teardownPlan['commands'] as $cmd)
            <div class="accordion-item border-danger">
                <h2 class="accordion-header">
                    <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#tdcmd{{ $cmd['step'] }}">
                        <span class="badge bg-danger me-2">Step {{ $cmd['step'] }}</span>
                        {{ $cmd['label'] }}
                    </button>
                </h2>
                <div id="tdcmd{{ $cmd['step'] }}" class="accordion-collapse collapse" data-bs-parent="#teardownAccordion">
                    <div class="accordion-body">
                        <p class="text-secondary small">{{ $cmd['description'] }}</p>
                        <div class="bg-light border rounded p-3">
                            <code class="d-block user-select-all text-dark text-break" style="font-size: 0.85rem;">{{ $cmd['command'] }}</code>
                        </div>
                        <div class="d-flex gap-1 mt-2">
                            <button type="button" class="btn btn-sm btn-outline-secondary copy-btn"
                                    data-command="{{ base64_encode($cmd['command']) }}" title="Copy to clipboard">
                                <i class="bi bi-clipboard me-1"></i> Copy
                            </button>
                        </div>
                        <div class="cmd-output mt-2 d-none" id="output-step-{{ $cmd['step'] }}">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <small class="fw-semibold">Output</small>
                                <span class="badge bg-secondary cmd-exit-code"></span>
                            </div>
                            <pre class="bg-dark text-light p-2 rounded small mb-0 cmd-stdout" style="max-height: 300px; overflow-y: auto;"></pre>
                            <pre class="bg-danger bg-opacity-10 text-danger p-2 rounded small mb-0 mt-1 cmd-stderr d-none" style="max-height: 150px; overflow-y: auto;"></pre>
                        </div>
                    </div>
                </div>
            </div>
            @endforeach
        </div>
    </div>
</div>
@endif

@endsection

{{-- Execution output modal --}}
<div class="modal fade" id="execModal" tabindex="-1" aria-labelledby="execModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <div class="eyebrow">COMMAND EXECUTION</div>
                    <h2 class="modal-title h5" id="execModalTitle">Running command...</h2>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div id="execSpinner" class="text-center py-4">
                    <div class="spinner-border text-primary mb-2" role="status"></div>
                    <p class="text-secondary mb-0">Executing {{ strtoupper($account->provider) }} CLI command. This may take a moment...</p>
                </div>
                <div id="execResult" class="d-none">
                    <div class="d-flex align-items-center gap-2 mb-3">
                        <span id="execStatusBadge" class="badge"></span>
                        <span id="execExitCode" class="text-secondary small"></span>
                    </div>
                    <h6 class="mb-1">Standard output</h6>
                    <pre id="execStdout" class="bg-dark text-light p-3 rounded small" style="max-height: 400px; overflow-y: auto;"></pre>
                    <div id="execStderrContainer" class="mt-3 d-none">
                        <h6 class="mb-1 text-danger">Standard error</h6>
                        <pre id="execStderr" class="bg-danger bg-opacity-10 text-danger p-3 rounded small" style="max-height: 200px; overflow-y: auto;"></pre>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

@push('styles')
<style>
@keyframes spin { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }
.spin { animation: spin 1s linear infinite; display: inline-block; }
</style>
@endpush

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('connectivityForm');
    const modeRadios = document.querySelectorAll('input[name="connectivity_mode"]');
    const modeConfig = document.getElementById('modeConfig');
    const saveBtn = form.querySelector('button[type="submit"]');
    const hasManualSteps = @json(!empty($plan['manual_steps'] ?? []));

    // ── Step dependency matrix (field name → affected step numbers) ──
    const stepDeps = @json($plan['step_deps']['fields'] ?? []);
    const stepDepsData = stepDeps;
    const originalFieldValues = {};
    form.querySelectorAll('input[name^="config["], select[name^="config["]').forEach(el => {
        originalFieldValues[el.name] = el.value;
    });

    function highlightAffectedSteps() {
        const changedFields = [];
        form.querySelectorAll('input[name^="config["], select[name^="config["]').forEach(el => {
            if (el.value !== (originalFieldValues[el.name] ?? '')) {
                // Extract field key from config[field_name]
                const key = el.name.match(/config\[(.+?)\]/)?.[1];
                if (key) changedFields.push(key);
            }
        });

        // Compute union of affected step numbers
        const affected = new Set();
        changedFields.forEach(field => {
            (stepDepsData[field]?.affected_steps || []).forEach(s => affected.add(s));
        });

        // Highlight / grey-out steps
        document.querySelectorAll('#commandsAccordion .accordion-item, #verifyAccordion .accordion-item').forEach(item => {
            const header = item.querySelector('.accordion-button');
            const stepMatch = header?.textContent?.match(/Step (\d+)/);
            if (!stepMatch) return;
            const stepNum = parseInt(stepMatch[1]);

            if (changedFields.length === 0) {
                // No fields changed — reset all to normal
                item.classList.remove('step-affected', 'step-unaffected');
            } else if (affected.has(stepNum)) {
                item.classList.add('step-affected');
                item.classList.remove('step-unaffected');
            } else {
                item.classList.add('step-unaffected');
                item.classList.remove('step-affected');
            }
        });
    }

    // Debounced change handler for config fields
    let depsTimeout;
    form.addEventListener('input', function(e) {
        if (e.target.name?.startsWith('config[')) {
            clearTimeout(depsTimeout);
            depsTimeout = setTimeout(highlightAffectedSteps, 200);
        }
    });
    form.addEventListener('change', function(e) {
        if (e.target.name?.startsWith('config[')) {
            clearTimeout(depsTimeout);
            depsTimeout = setTimeout(highlightAffectedSteps, 200);
        }
    });

    // Reset highlights on save
    form.addEventListener('submit', function() {
        form.querySelectorAll('input[name^="config["], select[name^="config["]').forEach(el => {
            originalFieldValues[el.name] = el.value;
        });
        document.querySelectorAll('.step-affected, .step-unaffected').forEach(el => {
            el.classList.remove('step-affected', 'step-unaffected');
        });
    });


    function decodeCommand(encoded) {
        return atob(encoded);
    }

    let originalMode = document.querySelector('input[name="connectivity_mode"]:checked')?.value;

    function updateFields() {
        const selected = document.querySelector('input[name="connectivity_mode"]:checked');
        if (!selected) return;

        const isNone = selected.value === 'none';
        modeConfig.classList.toggle('d-none', isNone);

        // If mode changed, auto-save so the provisioning plan updates
        if (selected.value !== originalMode) {
            saveBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Updating plan...';
            saveBtn.disabled = true;
            form.requestSubmit();
        }
    }

    modeRadios.forEach(r => r.addEventListener('change', updateFields));

    // Check if manual steps should be unlocked on page load
    function checkManualSteps() {
        const allRunBtns = document.querySelectorAll('#commandsAccordion .run-btn');
        if (allRunBtns.length === 0) return;
        let allDone = true;
        allRunBtns.forEach(b => {
            const s = b.dataset.step;
            const out = document.getElementById('output-step-' + s);
            if (!out || out.classList.contains('d-none')) allDone = false;
            else {
                const badge = out.querySelector('.cmd-exit-code');
                if (!badge || badge.textContent !== 'OK') allDone = false;
            }
        });
        const gate = document.getElementById('manualStepsGate');
        const doneBtn = document.getElementById('manualDoneBtn');
        if (allDone) {
            if (gate) gate.classList.add('d-none');
            if (doneBtn) doneBtn.classList.remove('d-none');
        }
    }
    checkManualSteps();

    // Mark manual steps complete button
    const markManualBtn = document.getElementById('markManualDoneBtn');
    if (markManualBtn) {
        markManualBtn.addEventListener('click', function () {
            this.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Marking...';
            this.disabled = true;
            const provForm = document.getElementById('provisionForm');
            if (provForm) provForm.requestSubmit();
        });
    }

    // Copy buttons
    document.querySelectorAll('.copy-btn').forEach(btn => {
        btn.addEventListener('click', function () {
            const cmd = decodeCommand(this.dataset.command);
            navigator.clipboard.writeText(cmd).then(() => {
                const orig = this.innerHTML;
                this.innerHTML = '<i class="bi bi-check-lg me-1"></i> Copied!';
                this.classList.add('btn-success');
                this.classList.remove('btn-outline-secondary');
                setTimeout(() => {
                    this.innerHTML = orig;
                    this.classList.remove('btn-success');
                    this.classList.add('btn-outline-secondary');
                }, 1500);
            });
        });
    });

    // Run buttons — show in modal
    const execModal = new bootstrap.Modal(document.getElementById('execModal'));
    const execSpinner = document.getElementById('execSpinner');
    const execResult = document.getElementById('execResult');
    const execTitle = document.getElementById('execModalTitle');
    const execStatusBadge = document.getElementById('execStatusBadge');
    const execExitCode = document.getElementById('execExitCode');
    const execStdout = document.getElementById('execStdout');
    const execStderr = document.getElementById('execStderr');
    const execStderrContainer = document.getElementById('execStderrContainer');

    document.querySelectorAll('.run-btn').forEach(btn => {
        btn.addEventListener('click', function () {
            const step = this.dataset.step;
            const command = decodeCommand(this.dataset.command);
            const label = this.dataset.label;
            const csrf = document.querySelector('meta[name=\"csrf-token\"]')?.content || '';

            // Show modal with spinner
            execTitle.textContent = 'Step ' + step + ': ' + label;
            execSpinner.classList.remove('d-none');
            execResult.classList.add('d-none');
            execStderrContainer.classList.add('d-none');
            execModal.show();

            // Disable the button while running
            this.disabled = true;
            const origHtml = this.innerHTML;
            this.innerHTML = '<span class=\"spinner-border spinner-border-sm me-1\"></span>Running...';

            fetch('{{ route('cloud-accounts.connectivity.execute', $account) }}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                    'Accept': 'application/json',
                },
                body: JSON.stringify({ command: command, step: parseInt(step) }),
            })
            .then(response => response.json())
            .then(data => {
                execSpinner.classList.add('d-none');
                execResult.classList.remove('d-none');

                if (data.success) {
                    execStatusBadge.className = 'badge bg-success';
                    execStatusBadge.textContent = 'Success';
                } else {
                    execStatusBadge.className = 'badge bg-danger';
                    execStatusBadge.textContent = 'Failed';
                }

                execExitCode.textContent = 'Exit code: ' + (data.exit_code !== undefined ? data.exit_code : 'N/A');
                execStdout.textContent = data.stdout || data.error || '(no output)';

                if (data.stderr && !data.success) {
                    execStderr.textContent = data.stderr;
                    execStderrContainer.classList.remove('d-none');
                }

                // Also show inline in the accordion
                const inlineOutput = document.getElementById('output-step-' + step);
                if (inlineOutput) {
                    inlineOutput.classList.remove('d-none');
                    const inlineCode = inlineOutput.querySelector('.cmd-exit-code');
                    const inlineStdout = inlineOutput.querySelector('.cmd-stdout');
                    const inlineStderr = inlineOutput.querySelector('.cmd-stderr');
                    if (inlineCode) {
                        inlineCode.textContent = data.success ? 'OK' : 'Exit ' + (data.exit_code ?? '?');
                        inlineCode.className = 'badge ' + (data.success ? 'bg-success' : 'bg-danger') + ' cmd-exit-code';
                    }
                    if (inlineStdout) inlineStdout.textContent = data.stdout || data.error || '(no output)';
                    if (inlineStderr && data.stderr && !data.success) {
                        inlineStderr.textContent = data.stderr;
                        inlineStderr.classList.remove('d-none');
                    }
                }

                // ── Auto-mark provisioned when all CLI steps succeed ──
                if (data.success) {
                    const allRunBtns = document.querySelectorAll('#commandsAccordion .run-btn');
                    let allSucceeded = true;
                    allRunBtns.forEach(b => {
                        const s = b.dataset.step;
                        const out = document.getElementById('output-step-' + s);
                        if (!out || out.classList.contains('d-none')) {
                            allSucceeded = false;
                        } else {
                            const badge = out.querySelector('.cmd-exit-code');
                            if (!badge || badge.textContent !== 'OK') allSucceeded = false;
                        }
                    });

                    // Unlock manual steps
                    if (allSucceeded && !hasManualSteps) {
                        const gate = document.getElementById('manualStepsGate');
                        const doneBtn = document.getElementById('manualDoneBtn');
                        if (gate) gate.classList.add('d-none');
                        if (doneBtn) doneBtn.classList.remove('d-none');
                    }
                    checkManualSteps();

                    if (allSucceeded) {
                        const provisionForm = document.getElementById('provisionForm');
                        if (provisionForm) {
                            const provBtn = document.getElementById('provisionBtn');
                            if (provBtn) {
                                provBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Marking...';
                                provBtn.disabled = true;
                            }
                            fetch(provisionForm.action, {
                                method: 'POST',
                                headers: {
                                    'X-CSRF-TOKEN': csrf,
                                    'Accept': 'application/json',
                                },
                            }).then(() => {
                                // Update status panel
                                const statusBadge = document.querySelector('#statusPanel .badge');
                                const statusDd = document.querySelector('#statusPanel dd:last-child');
                                if (statusBadge) {
                                    statusBadge.className = 'badge bg-success';
                                    statusBadge.innerHTML = '<i class="bi bi-check-circle me-1"></i>Provisioned';
                                }
                                if (statusDd) statusDd.textContent = 'All resources are provisioned. Connectivity is configured.';
                                // Hide provision button
                                if (provBtn) provBtn.closest('.card-footer').remove();
                                // Update header badge
                                const headerBadge = document.querySelector('.card-header .badge');
                                if (headerBadge) {
                                    headerBadge.className = 'badge bg-success';
                                    headerBadge.innerHTML = '<i class="bi bi-check-circle me-1"></i> Provisioned';
                                }
                            });
                        }
                    }
                }
            })
            .catch(err => {
                execSpinner.classList.add('d-none');
                execResult.classList.remove('d-none');
                execStatusBadge.className = 'badge bg-danger';
                execStatusBadge.textContent = 'Error';
                execStdout.textContent = 'Request failed: ' + err.message;
            })
            .finally(() => {
                this.disabled = false;
                this.innerHTML = origHtml;
            });
        });
    });
});

async function verifyAccount() {
    const btn = document.getElementById('verifyBtn');
    const label = document.getElementById('verifyLabel');
    const icon = btn.querySelector('i');
    const originalText = label.textContent;
    const originalIcon = icon.className;

    btn.disabled = true;
    label.textContent = 'Verifying...';
    icon.className = 'bi bi-arrow-repeat spin';

    try {
        const resp = await fetch('{{ route('cloud-accounts.verify', $account) }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                'Accept': 'application/json',
            },
        });
        const result = await resp.json();

        if (result.ok) {
            label.textContent = '✓ Verified';
            icon.className = 'bi bi-check-circle-fill';
            btn.classList.remove('btn-outline-info'); btn.classList.add('btn-outline-success');
            showToast('Credentials verified — ' + (result.details?.resource_count ?? 0) + ' resource(s) found.', 'success');
        } else {
            label.textContent = '✗ Failed';
            icon.className = 'bi bi-exclamation-triangle-fill';
            btn.classList.remove('btn-outline-info'); btn.classList.add('btn-outline-danger');
            showToast(result.message || 'Credential verification failed.', 'danger');
        }
    } catch (err) {
        label.textContent = '✗ Error';
        icon.className = 'bi bi-exclamation-triangle-fill';
        btn.classList.remove('btn-outline-info'); btn.classList.add('btn-outline-danger');
        showToast('Network error — could not reach the verification service. Check that the worker is running.', 'danger');
    }
    btn.disabled = false;
    setTimeout(() => {
        label.textContent = originalText; icon.className = originalIcon;
        btn.classList.remove('btn-outline-success', 'btn-outline-danger');
        btn.classList.add('btn-outline-info');
    }, 10000);
}

function showToast(message, type) {
    // Remove any existing toast
    const existing = document.querySelector('.verify-toast');
    if (existing) existing.remove();

    const toast = document.createElement('div');
    toast.className = 'verify-toast alert alert-' + type + ' alert-dismissible fade show position-fixed bottom-0 end-0 m-3';
    toast.style.zIndex = '9999';
    toast.style.maxWidth = '500px';
    toast.role = 'alert';
    toast.innerHTML = message +
        '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>';
    document.body.appendChild(toast);

    // Auto-dismiss after 12 seconds
    setTimeout(() => { if (toast.parentNode) toast.remove(); }, 12000);
}
</script>
@endpush
