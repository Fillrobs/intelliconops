@extends('layouts.app')
@section('title', 'Cloud accounts')
@section('content')
<div class="d-flex justify-content-between align-items-end mb-4"><div><div class="eyebrow">ADMINISTRATION</div><h1 class="page-title">Cloud accounts</h1><p class="text-secondary mb-0">Provider credentials are encrypted at rest and only sent to the internal worker.</p></div><a href="{{ route('cloud-accounts.create') }}" class="btn btn-primary"><i class="bi bi-plus-lg"></i> Add account</a></div>
<div class="card panel-card"><div class="table-responsive"><table class="table align-middle mb-0 card-responsive"><thead><tr><th>Name</th><th>Provider</th><th>Account / subscription</th><th>Provider identity</th><th>Groups</th><th>Enabled</th><th>Actions</th></tr></thead><tbody>@forelse($accounts as $account)@php
    $boundary = match ($account->provider) {
        'aws' => $account->settings['aws_account_id'] ?? '—',
        'azure' => $account->subscription_id ?: '—',
        'gcp' => $account->settings['gcp_project_id'] ?? '—',
        default => 'Simulator',
    };
    $identity = match ($account->provider) {
        'aws' => $account->settings['aws_role_arn'] ?? '—',
        'azure' => $account->tenant_id ?: '—',
        'gcp' => $account->settings['gcp_service_account_email'] ?? '—',
        default => 'Local only',
    };
@endphp<tr><td data-label="Name" class="fw-semibold">{{ $account->name }}</td><td data-label="Provider">@php
    $cloud = match($account->provider) {
        'aws' => ['label' => 'Amazon Web Services', 'short' => 'AWS', 'class' => 'aws'],
        'azure' => ['label' => 'Microsoft Azure', 'short' => 'Azure', 'class' => 'azure'],
        'gcp' => ['label' => 'Google Cloud Platform', 'short' => 'GCP', 'class' => 'gcp'],
        default => ['label' => 'Simulator', 'short' => 'Sim', 'class' => 'other'],
    };
@endphp
<div class="cloud-provider cloud-provider-{{ $cloud['class'] }}" aria-label="{{ $cloud['label'] }} cloud account">
    <span class="cloud-provider-icon" aria-hidden="true"><i class="bi bi-cloud-fill"></i></span>
    <span class="cloud-provider-copy"><span class="cloud-provider-name" title="{{ $cloud['label'] }}">{{ $cloud['short'] }}</span></span>
</div></td><td data-label="Account / subscription"><code>{{ $boundary }}</code></td><td data-label="Provider identity"><code class="text-break">{{ $identity }}</code></td><td data-label="Groups">{{ $account->groups_count }}</td><td data-label="Enabled"><span class="status {{ $account->enabled ? 'status-succeeded' : '' }}">{{ $account->enabled ? 'Enabled' : 'Disabled' }}</span>
@if($account->provider === 'aws')
    @php $connState = $account->connectivity_state; @endphp
    @if(!empty($connState['provisioned']))
        <span class="d-block small text-success mt-1">Connectivity ready</span>
    @else
        <span class="d-block small text-secondary mt-1">Adapter planned</span>
    @endif
@endif
</td><td><a href="{{ route('cloud-accounts.edit', $account) }}" class="btn btn-sm btn-outline-primary"><i class="bi bi-pencil me-1"></i>Edit</a>@if($account->supportsConnectivity())<a href="{{ route('cloud-accounts.connectivity', [$account, $account->provider]) }}" class="btn btn-sm btn-outline-secondary ms-1"><i class="bi bi-diagram-3 me-1"></i>Connectivity</a>@endif
@php
    $isWireGuard = in_array($account->connectivity_mode, [\App\Enums\ConnectivityMode::DigitalOcean, \App\Enums\ConnectivityMode::AwsVpc, \App\Enums\ConnectivityMode::GcpVpc]);
    $hasTunnelConfig = $isWireGuard && !empty($account->connectivity_state['host_wg_config']);
    $tunnelActive = in_array($account->id, $activeTunnelAccountIds ?? [], true);
    $th = $tunnelHealth[$account->id] ?? null;
@endphp
@if($hasTunnelConfig)
    @if($tunnelActive)
        <span class="status status-succeeded ms-1"><i class="bi bi-shield-check me-1"></i>Tunnel active</span>
    @else
        <form method="POST" action="{{ route('cloud-accounts.connectivity.activate', $account) }}" class="d-inline">@csrf<button type="submit" class="btn btn-sm btn-success ms-1"><i class="bi bi-plug me-1"></i>Activate tunnel</button></form>
    @endif
    @if($th)
        @if($th['healthy'])
            <span class="ms-1 small text-success" title="Last handshake: {{ $th['handshake_seconds'] }}s ago"><i class="bi bi-check-circle-fill"></i></span>
        @else
            <span class="ms-1 small text-warning" title="Last handshake: {{ $th['handshake_seconds'] ?? 'never' }}"><i class="bi bi-exclamation-triangle-fill"></i></span>
            <form method="POST" action="{{ route('cloud-accounts.repair-tunnel', $account) }}" class="d-inline">@csrf<button type="submit" class="btn btn-sm btn-outline-warning ms-1"><i class="bi bi-wrench me-1"></i>Repair</button></form>
        @endif
    @endif
    @php $natOn = $account->connectivity_config['workload_nat_enabled'] ?? false; @endphp
    <span class="ms-1 small {{ $natOn ? 'text-success' : 'text-secondary' }}">
        <i class="bi bi-{{ $natOn ? 'globe2' : 'globe' }} me-1"></i>{{ $natOn ? 'NAT on' : 'NAT off' }}
    </span>
@endif
</td></tr>@empty<tr><td colspan="7" class="empty-state">No cloud accounts configured.</td></tr>@endforelse</tbody></table></div></div>
@endsection
