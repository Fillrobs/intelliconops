@if($projection['steps'] === [])
    <div class="alert alert-secondary mb-0">This Blueprint version has no OpenTofu step.</div>
@else
    <div class="d-flex flex-wrap gap-2 mb-3">
        @foreach($projection['workflow_sequence'] as $step)
            <span class="badge {{ $step['type'] === 'opentofu' ? 'bg-primary' : 'bg-secondary' }} text-wrap">
                {{ $step['context_label'] }} · {{ $step['position'] }}. {{ $step['name'] }} ({{ $step['type'] }})
            </span>
        @endforeach
    </div>
    @foreach($projection['steps'] as $step)
        <div class="border rounded p-3 mb-3">
            <div class="small text-secondary mb-1">{{ $step['context_label'] }} · step {{ $step['position'] }} · key: {{ $step['key'] }}</div>
            <div class="fw-semibold">{{ $step['name'] }}</div>
            <div class="small text-secondary">Controlled module reference</div>
            <div class="fw-semibold"><code>{{ $step['module_key'] ?? 'Unresolved module' }}</code> · v{{ $step['module_version'] ?? '?' }}</div>
            @if($step['module_available'])
                <p class="small text-secondary mb-2">{{ $step['description'] }} Provider: {{ strtoupper($step['provider']) }} · Catalogue risk: {{ $step['risk'] }}</p>
                <div class="small font-monospace text-secondary text-break mb-2">Module source directory: {{ $step['source_directory'] }}</div>
            @else
                <p class="small text-danger mb-2">Module version unavailable in the controlled catalogue.</p>
            @endif
            <div class="small text-break mb-2 {{ $step['source_pinned'] ? 'text-success' : 'text-warning' }}">
                {{ $step['source_pinned'] ? 'Pinned source SHA-256: '.$step['source_checksum'] : 'Module source has not been pinned.' }}
            </div>
            @if($step['source_url'])
                <details class="border rounded p-2 mb-3" data-reviewed-module-source="{{ $step['source_url'] }}">
                    <summary class="text-primary fw-semibold small">Inspect {{ $projection['identity']['kind'] === 'review' ? 'reviewed' : 'controlled' }} OpenTofu source</summary>
                    <div class="mt-2" data-source-content></div>
                </details>
            @endif
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-2">
                    <thead><tr><th>Module input</th><th>Binding / value</th><th>Contract</th><th>Internal note</th></tr></thead>
                    <tbody>
                    @foreach($step['inputs'] as $input)
                        <tr>
                            <td><code>{{ $input['name'] }}</code></td>
                            <td><code>{{ $input['binding_present'] ? (is_string($input['binding']) ? $input['binding'] : json_encode($input['binding'])) : 'Module default, if available' }}</code></td>
                            <td class="small text-secondary">{{ $input['description'] ?? 'Reviewed module input' }}{{ $input['required'] ? ' · Required' : ' · Optional' }}</td>
                            <td class="small" style="white-space: pre-wrap">{{ $input['internal_note'] ?? '—' }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <div class="small text-secondary">Declared module outputs: {{ implode(', ', $step['outputs']) ?: 'Unavailable' }}</div>
        </div>
    @endforeach
@endif
