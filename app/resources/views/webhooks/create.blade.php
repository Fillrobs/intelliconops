@extends('layouts.app')

@section('title', 'Add webhook')
@section('content')
<div class="row justify-content-center">
    <div class="col-lg-8">
        <h1 class="h3 mb-4">Add webhook
            <button type="button" class="btn btn-sm btn-link p-0 ms-1 align-baseline" data-bs-toggle="modal" data-bs-target="#helpWebhookModal" title="What are webhooks?"><i class="bi bi-question-circle-fill text-info small"></i></button>
        </h1>

        <div class="card panel-card">
            <div class="card-body p-4">
                <form method="post" action="{{ route('webhooks.store') }}">
                    @csrf
                    <div class="mb-3">
                        <label class="form-label">Name</label>
                        <input name="name" class="form-control" required placeholder="e.g. Slack notifications">
                    </div>
                    <div class="mb-3">
                        <label class="form-label">URL</label>
                        <input name="url" type="url" class="form-control" required placeholder="https://hooks.example.com/intelliconops">
                        <div class="form-text">HTTPS endpoints only. The URL must accept POST with JSON body.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Secret <span class="text-danger">*</span></label>
                        <div class="input-group">
                            <input name="secret" id="webhookSecret" class="form-control font-monospace" required minlength="16"
                                   placeholder="At least 16 characters">
                            <button type="button" class="btn btn-outline-secondary" onclick="generateSecret()">Generate</button>
                        </div>
                        <div class="form-text">Used for HMAC-SHA256 signing. Save this — it will be sent in <code>X-IntelliconOps-Signature</code>.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Events</label>
                        <div class="row g-2">
                            @foreach(['job.completed', 'job.failed', 'lease.expiring', 'approval.required', 'vm.created', 'vm.deleted', 'discovery.completed'] as $event)
                            <div class="col-md-6">
                                <div class="form-check">
                                    <input class="form-check-input" type="checkbox" name="events[]" value="{{ $event }}" id="evt_{{ Str::slug($event) }}">
                                    <label class="form-check-label small" for="evt_{{ Str::slug($event) }}">{{ $event }}</label>
                                </div>
                            </div>
                            @endforeach
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Description <span class="text-secondary">(optional)</span></label>
                        <textarea name="description" class="form-control" rows="2"></textarea>
                    </div>
                    <div class="d-flex gap-2">
                        <button type="submit" class="btn btn-primary" data-processing-label="Creating…">
                            <i class="bi bi-check-lg me-1"></i> Create webhook
                        </button>
                        <a href="{{ route('webhooks.index') }}" class="btn btn-outline-secondary">Cancel</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<script>
function generateSecret() {
    const chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
    let secret = '';
    for (let i = 0; i < 32; i++) secret += chars.charAt(Math.floor(Math.random() * chars.length));
    document.getElementById('webhookSecret').value = secret;
}
</script>

{{-- Reuse the same help modal as the index page --}}
@include('webhooks._help-modal')
@endsection
