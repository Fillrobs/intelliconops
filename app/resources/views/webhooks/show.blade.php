@extends('layouts.app')

@section('title', "Webhook: {$webhook->name}")
@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h1 class="h3 mb-1">{{ $webhook->name }}
            <button type="button" class="btn btn-sm btn-link p-0 ms-1 align-baseline" data-bs-toggle="modal" data-bs-target="#helpWebhookModal" title="What are webhooks?"><i class="bi bi-question-circle-fill text-info small"></i></button>
        </h1>
        <div class="small text-secondary">
            Created {{ $webhook->created_at->diffForHumans() }} by {{ $webhook->creator->name }}
            · <span class="badge bg-{{ $webhook->active ? 'success' : 'secondary' }}">{{ $webhook->active ? 'Active' : 'Inactive' }}</span>
        </div>
    </div>
    <div class="d-flex gap-2">
        <form method="post" action="{{ route('webhooks.test', $webhook) }}">
            @csrf
            <button class="btn btn-outline-primary btn-sm" data-processing-label="Sending…">
                <i class="bi bi-send me-1"></i> Test
            </button>
        </form>
        <form method="post" action="{{ route('webhooks.toggle', $webhook) }}">
            @csrf
            <button class="btn btn-outline-{{ $webhook->active ? 'warning' : 'success' }} btn-sm">
                <i class="bi bi-{{ $webhook->active ? 'pause' : 'play' }} me-1"></i>
                {{ $webhook->active ? 'Deactivate' : 'Activate' }}
            </button>
        </form>
        <form method="post" action="{{ route('webhooks.destroy', $webhook) }}" onsubmit="return confirm('Permanently delete this webhook?')">
            @csrf @method('DELETE')
            <button class="btn btn-outline-danger btn-sm"><i class="bi bi-trash me-1"></i> Delete</button>
        </form>
    </div>
</div>

<div class="row g-3 mb-4">
    <div class="col-md-8">
        <div class="card panel-card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Details</h2></div>
            <div class="card-body">
                <dl class="row mb-0">
                    <dt class="col-sm-3">URL</dt>
                    <dd class="col-sm-9 font-monospace small">{{ $webhook->url }}</dd>
                    <dt class="col-sm-3">Secret</dt>
                    <dd class="col-sm-9 font-monospace small">{{ Str::mask($webhook->secret, '*', 3, -3) }}</dd>
                    <dt class="col-sm-3">Events</dt>
                    <dd class="col-sm-9">@foreach($webhook->events as $e)<span class="badge bg-secondary me-1">{{ $e }}</span>@endforeach</dd>
                    @if($webhook->description)
                    <dt class="col-sm-3">Description</dt>
                    <dd class="col-sm-9">{{ $webhook->description }}</dd>
                    @endif
                </dl>
            </div>
        </div>
    </div>
    <div class="col-md-4">
        <div class="card panel-card h-100">
            <div class="card-header"><h2 class="h6 mb-0">Delivery stats</h2></div>
            <div class="card-body">
                @php
                    $total = $webhook->deliveries()->count();
                    $delivered = $webhook->deliveries()->where('status', 'delivered')->count();
                    $failed = $total - $delivered;
                @endphp
                <div class="fs-3 fw-bold">{{ $total }}</div>
                <div class="small text-secondary">Total deliveries</div>
                <div class="mt-2">
                    <span class="text-success fw-semibold">{{ $delivered }}</span> delivered ·
                    <span class="text-danger fw-semibold">{{ $failed }}</span> failed
                </div>
            </div>
        </div>
    </div>
</div>

<div class="card panel-card">
    <div class="card-header"><h2 class="h6 mb-0">Delivery log</h2></div>
    <table class="table table-sm table-hover mb-0">
        <thead>
            <tr>
                <th>Event</th>
                <th>Status</th>
                <th>Code</th>
                <th>Attempt</th>
                <th>Error</th>
                <th>Time</th>
            </tr>
        </thead>
        <tbody>
            @forelse($deliveries as $delivery)
            <tr>
                <td class="small">{{ $delivery->event }}</td>
                <td><span class="badge bg-{{ $delivery->status === 'delivered' ? 'success' : 'danger' }}">{{ $delivery->status }}</span></td>
                <td class="small">{{ $delivery->response_code ?? '—' }}</td>
                <td class="small">{{ $delivery->attempt }}</td>
                <td class="small text-danger text-truncate" style="max-width:200px;">{{ $delivery->error }}</td>
                <td class="small text-nowrap">{{ $delivery->created_at->diffForHumans() }}</td>
            </tr>
            @empty
            <tr><td colspan="6" class="text-center text-secondary py-3">No deliveries yet.</td></tr>
            @endforelse
        </tbody>
    </table>
    @if($deliveries->hasPages())
    <div class="card-footer">{{ $deliveries->links() }}</div>
    @endif
</div>

@include('webhooks._help-modal')
@endsection
