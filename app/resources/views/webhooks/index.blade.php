@extends('layouts.app')

@section('title', 'Webhooks')
@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h3 mb-0">Webhooks
        <button type="button" class="btn btn-sm btn-link p-0 ms-1 align-baseline" data-bs-toggle="modal" data-bs-target="#helpWebhookModal" title="What are webhooks?"><i class="bi bi-question-circle-fill text-info small"></i></button>
    </h1>
    <a href="{{ route('webhooks.create') }}" class="btn btn-primary btn-sm">
        <i class="bi bi-plus-lg me-1"></i> Add webhook
    </a>
</div>

<div class="card panel-card">
    <table class="table table-hover mb-0">
        <thead>
            <tr>
                <th>Name</th>
                <th>URL</th>
                <th>Events</th>
                <th>Status</th>
                <th>Last delivery</th>
                <th></th>
            </tr>
        </thead>
        <tbody>
            @forelse($webhooks as $webhook)
            <tr>
                <td>
                    <a href="{{ route('webhooks.show', $webhook) }}" class="fw-semibold text-decoration-none">{{ $webhook->name }}</a>
                    @if($webhook->description)
                    <div class="small text-secondary">{{ Str::limit($webhook->description, 60) }}</div>
                    @endif
                </td>
                <td class="small font-monospace text-truncate" style="max-width:200px;">{{ $webhook->url }}</td>
                <td>
                    @foreach($webhook->events as $event)
                    <span class="badge bg-secondary me-1">{{ $event }}</span>
                    @endforeach
                </td>
                <td>
                    <span class="badge bg-{{ $webhook->active ? 'success' : 'secondary' }}">{{ $webhook->active ? 'Active' : 'Inactive' }}</span>
                </td>
                <td class="small">
                    @if($webhook->latestDelivery)
                        <span class="text-{{ $webhook->latestDelivery->status === 'delivered' ? 'success' : 'danger' }}">
                            {{ $webhook->latestDelivery->status }}
                        </span>
                        <span class="text-secondary d-block">{{ $webhook->latestDelivery->created_at->diffForHumans() }}</span>
                    @else
                        <span class="text-secondary">—</span>
                    @endif
                </td>
                <td>
                    <div class="d-flex gap-1">
                        <form method="post" action="{{ route('webhooks.toggle', $webhook) }}">
                            @csrf
                            <button class="btn btn-sm btn-outline-secondary" title="{{ $webhook->active ? 'Deactivate' : 'Activate' }}">
                                <i class="bi bi-{{ $webhook->active ? 'pause' : 'play' }}"></i>
                            </button>
                        </form>
                        <form method="post" action="{{ route('webhooks.destroy', $webhook) }}" onsubmit="return confirm('Delete this webhook?')">
                            @csrf @method('DELETE')
                            <button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button>
                        </form>
                    </div>
                </td>
            </tr>
            @empty
            <tr><td colspan="6" class="text-center text-secondary py-4">No webhooks configured.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

@include('webhooks._help-modal')
@endsection
