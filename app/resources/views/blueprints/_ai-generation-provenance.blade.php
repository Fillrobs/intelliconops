<div class="card panel-card">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div>
            <h2 class="h5 mb-0"><i class="bi bi-stars me-2"></i>AI generation provenance</h2>
            <p class="small text-secondary mb-0">Immutable requests assembled by IntelliconOps and associated with this Blueprint.</p>
        </div>
        <span class="badge bg-secondary">{{ $aiGenerations->count() }} generation{{ $aiGenerations->count() === 1 ? '' : 's' }}</span>
    </div>
    <div class="card-body">
        <div class="alert alert-warning small">
            <i class="bi bi-shield-lock me-1"></i>
            These encrypted records may contain user intent and approved internal knowledge. Access requires <code>blueprints.author</code> and is audited.
        </div>
        @forelse($aiGenerations as $generation)
        <details class="border rounded mb-3 ai-provenance-entry" @if($loop->first) open @endif>
            <summary class="p-3 d-flex flex-wrap align-items-center gap-2" style="cursor:pointer;">
                <span class="fw-semibold">Generation #{{ $generation->id }}</span>
                <span class="badge bg-{{ $generation->status === 'succeeded' ? 'success' : ($generation->status === 'failed' ? 'danger' : 'warning') }}">{{ ucfirst($generation->status) }}</span>
                <span class="text-secondary small">{{ $generation->generator }}{{ $generation->model ? ' · '.$generation->model : '' }} · {{ $generation->created_at->format('d M Y H:i:s') }}</span>
            </summary>
            <div class="border-top p-3">
                <dl class="row small mb-3">
                    <dt class="col-md-3">Requested by</dt><dd class="col-md-9">{{ $generation->user?->name ?? 'Unknown user' }}</dd>
                    <dt class="col-md-3">User-prompt digest</dt><dd class="col-md-9"><code>{{ $generation->prompt_sha256 }}</code></dd>
                    <dt class="col-md-3">Assembled-request digest</dt><dd class="col-md-9"><code>{{ $generation->llm_request_checksum ?? 'Not available' }}</code></dd>
                    <dt class="col-md-3">Generated-output digest</dt><dd class="col-md-9"><code>{{ $generation->output_checksum ?? 'Not recorded' }}</code></dd>
                </dl>
                @if($generation->llm_request_snapshot)
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <strong>Request sent to the AI service</strong>
                    <span class="badge bg-light text-dark">{{ $generation->llm_request_snapshot['description'] ?? 'LLM request' }}</span>
                </div>
                @if(data_get($generation->llm_request_snapshot, 'provenance.reconstructed'))
                <div class="alert alert-info small">
                    <strong>Reconstructed provenance.</strong>
                    This request was rebuilt from retained checksums and immutable evidence because the original outbound request was not stored.
                    {{ data_get($generation->llm_request_snapshot, 'provenance.limitations') }}
                </div>
                @endif
                @include('blueprints._ai-generation-request', ['snapshot' => $generation->llm_request_snapshot])
                @else
                <div class="alert alert-secondary mb-0">No outbound LLM request was captured. This generation used the safe local assistant, predates request capture, or failed before an external request was sent.</div>
                @endif
            </div>
        </details>
        @empty
        <div class="text-secondary">No AI generation record is associated with this Blueprint. A new external AI generation or revision request will be recorded here when it is sent.</div>
        @endforelse
    </div>
</div>
