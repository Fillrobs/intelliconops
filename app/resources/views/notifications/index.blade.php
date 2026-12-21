@extends('layouts.app')

@section('title', 'Notifications')
@section('content')
<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h3 mb-0">Notifications</h1>
    @if($notifications->whereNull('read_at')->count() > 0)
    <form method="post" action="{{ route('notifications.mark-all-read') }}">
        @csrf
        <button class="btn btn-outline-secondary btn-sm">Mark all as read</button>
    </form>
    @endif
</div>

<div class="card panel-card">
    <div class="list-group list-group-flush">
        @forelse($notifications as $notification)
        <a href="{{ $notification->action_url ? route('notifications.go', $notification) : '#' }}"
           class="list-group-item list-group-item-action {{ $notification->read_at ? '' : 'bg-light fw-semibold' }}">
            <div class="d-flex gap-3 align-items-start">
                <span class="mt-1 text-{{ $notification->level === 'error' ? 'danger' : ($notification->level === 'warning' ? 'warning' : ($notification->level === 'success' ? 'success' : 'secondary')) }}">
                    <i class="bi bi-{{ $notification->level === 'error' ? 'exclamation-triangle-fill' : ($notification->level === 'warning' ? 'clock-fill' : ($notification->level === 'success' ? 'check-circle-fill' : 'info-circle-fill')) }} fs-5"></i>
                </span>
                <div class="flex-grow-1 min-w-0">
                    <div>{{ $notification->subject }}</div>
                    @if($notification->body)
                    <div class="text-secondary small text-truncate">{{ $notification->body }}</div>
                    @endif
                    @if($notification->context)
                    <div class="mt-1">
                        @if(!empty($notification->context['vm_name']))
                        <span class="badge bg-secondary me-1">{{ $notification->context['vm_name'] }}</span>
                        @endif
                        @if(!empty($notification->context['action']))
                        <span class="badge bg-info me-1">{{ $notification->context['action'] }}</span>
                        @endif
                    </div>
                    @endif
                </div>
                <small class="text-nowrap text-secondary">{{ $notification->created_at->diffForHumans() }}</small>
            </div>
        </a>
        @empty
        <div class="list-group-item text-center text-secondary py-5">
            <i class="bi bi-bell-slash fs-2 d-block mb-2"></i>
            No notifications yet.
        </div>
        @endforelse
    </div>
</div>

<div class="mt-3">
    {{ $notifications->links() }}
</div>
@endsection
