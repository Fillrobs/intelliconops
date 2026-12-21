@php
    $body = data_get($snapshot, 'request_body', $snapshot);
    $messages = is_array($body['messages'] ?? null) ? $body['messages'] : [];
    $systemMessage = collect($messages)->firstWhere('role', 'system');
    $userMessage = collect($messages)->firstWhere('role', 'user');
    $decodedUserMessage = isset($userMessage['content']) && is_string($userMessage['content'])
        ? json_decode($userMessage['content'], true)
        : null;
    $payload = is_array($decodedUserMessage) ? $decodedUserMessage : $body;
    $intent = $payload['intent'] ?? $payload['prompt'] ?? null;
    $target = is_array($payload['target'] ?? null) ? $payload['target'] : [];
    $knowledge = $payload['approved_knowledge'] ?? $payload['knowledge'] ?? [];
    $modules = $payload['approved_iac_modules'] ?? [];
    $vaultReferences = $payload['available_vault_references'] ?? [];
    $currentBlueprint = $payload['current_blueprint'] ?? null;
    $contract = $payload['contract'] ?? null;
    $settings = collect($body)->except([
        'messages', 'intent', 'prompt', 'target', 'approved_knowledge', 'knowledge',
        'approved_iac_modules', 'available_vault_references', 'current_blueprint', 'contract',
    ])->all();
    $displayValue = static fn (mixed $value): string => match (true) {
        is_bool($value) => $value ? 'true' : 'false',
        $value === null => '—',
        is_scalar($value) => (string) $value,
        default => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
    };
@endphp

<div class="ai-provenance-request">
    @if($settings !== [])
    <section class="mb-4">
        <h3 class="h6 text-uppercase text-secondary mb-2">Request settings</h3>
        <div class="row g-2 ai-provenance-grid">
            @foreach($settings as $key => $value)
            <div class="col-sm-6 col-xl-3">
                <div class="border rounded bg-light p-2 h-100">
                    <div class="small text-secondary">{{ str($key)->replace('_', ' ')->title() }}</div>
                    <div class="fw-semibold ai-provenance-value">{{ $displayValue($value) }}</div>
                </div>
            </div>
            @endforeach
        </div>
    </section>
    @endif

    @if(is_array($systemMessage) && isset($systemMessage['content']))
    <details class="border rounded mb-3">
        <summary class="p-3 fw-semibold">System instructions</summary>
        <pre class="ai-provenance-json bg-light border-top p-3 mb-0"><code>{{ $systemMessage['content'] }}</code></pre>
    </details>
    @endif

    @if($intent)
    <section class="mb-3">
        <h3 class="h6 text-uppercase text-secondary mb-2">User intent</h3>
        <div class="alert alert-primary mb-0 ai-provenance-value">{{ $intent }}</div>
    </section>
    @endif

    @if($target !== [])
    <section class="mb-3">
        <h3 class="h6 text-uppercase text-secondary mb-2">Target</h3>
        <div class="d-flex flex-wrap gap-2">
            @foreach($target as $key => $value)
            <span class="badge bg-light text-dark border fs-6 fw-normal"><span class="text-secondary">{{ str($key)->replace('_', ' ')->title() }}:</span> {{ $displayValue($value) }}</span>
            @endforeach
        </div>
    </section>
    @endif

    @if(is_array($currentBlueprint))
    <details class="border rounded mb-3">
        <summary class="p-3 fw-semibold">Blueprint supplied for revision</summary>
        <pre class="ai-provenance-json bg-dark text-light border-top p-3 mb-0"><code>{{ json_encode($currentBlueprint, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</code></pre>
    </details>
    @endif

    @if(is_array($knowledge) && $knowledge !== [])
    <section class="mb-3">
        <h3 class="h6 text-uppercase text-secondary mb-2">Approved Automation Knowledge <span class="badge bg-secondary">{{ count($knowledge) }}</span></h3>
        <div class="row g-2 ai-provenance-grid">
            @foreach($knowledge as $item)
            <div class="col-xl-6">
                <details class="border rounded h-100">
                    <summary class="p-3">
                        <span class="fw-semibold">{{ $item['title'] ?? 'Knowledge source' }}</span>
                        @if($item['provider'] ?? null)<span class="badge bg-light text-dark border ms-1">{{ strtoupper($item['provider']) }}</span>@endif
                        @if($item['os_family'] ?? null)<span class="badge bg-light text-dark border">{{ ucfirst($item['os_family']) }}</span>@endif
                    </summary>
                    <div class="border-top p-3">
                        <dl class="row small mb-2">
                            <dt class="col-sm-4">Source / revision</dt><dd class="col-sm-8 ai-provenance-value">#{{ $item['source_id'] ?? $item['id'] ?? '—' }} / #{{ $item['source_revision_id'] ?? '—' }}</dd>
                            <dt class="col-sm-4">Chunk</dt><dd class="col-sm-8 ai-provenance-value">#{{ $item['chunk_id'] ?? '—' }}</dd>
                            @if(data_get($item, 'retrieval.selection_reason') === 'mandatory')
                            <dt class="col-sm-4">Retrieval</dt><dd class="col-sm-8">Mandatory policy context · {{ data_get($item, 'retrieval.validator_key') }}</dd>
                            @elseif(data_get($item, 'retrieval.lexical_rank') || data_get($item, 'retrieval.semantic_rank'))
                            <dt class="col-sm-4">Retrieval</dt><dd class="col-sm-8">Lexical {{ data_get($item, 'retrieval.lexical_rank') ?? '—' }} · semantic {{ data_get($item, 'retrieval.semantic_rank') ?? '—' }} · fused {{ data_get($item, 'retrieval.fusion_rank') ?? '—' }}</dd>
                            @endif
                        </dl>
                        <div class="ai-provenance-text-block bg-light border rounded p-3">{{ $item['content'] ?? 'No excerpt recorded.' }}</div>
                    </div>
                </details>
            </div>
            @endforeach
        </div>
    </section>
    @endif

    @if(is_array($modules) && $modules !== [])
    <section class="mb-3">
        <h3 class="h6 text-uppercase text-secondary mb-2">Approved IaC modules <span class="badge bg-secondary">{{ count($modules) }}</span></h3>
        @foreach($modules as $module)
        <div class="border rounded p-3 mb-2 ai-provenance-value">
            <div class="d-flex flex-wrap gap-2 align-items-center mb-1">
                <code class="fw-semibold">{{ $module['module_key'] ?? 'Unknown module' }}</code>
                @if($module['module_version'] ?? null)<span class="badge bg-primary">v{{ $module['module_version'] }}</span>@endif
                @if($module['engine'] ?? null)<span class="badge bg-light text-dark border">{{ $module['engine'] }}</span>@endif
            </div>
            @if($module['description'] ?? null)<div class="small text-secondary">{{ $module['description'] }}</div>@endif
        </div>
        @endforeach
    </section>
    @endif

    @if(is_array($vaultReferences) && $vaultReferences !== [])
    <section class="mb-3">
        <h3 class="h6 text-uppercase text-secondary mb-2">Available vault references</h3>
        <div class="d-flex flex-wrap gap-2">
            @foreach($vaultReferences as $reference)
            <span class="badge bg-light text-dark border ai-provenance-value"><i class="bi bi-key me-1"></i>{{ $reference['reference'] ?? 'Unknown reference' }}{{ isset($reference['type']) ? ' · '.$reference['type'] : '' }}</span>
            @endforeach
        </div>
    </section>
    @endif

    @if(is_array($contract))
    <details class="border rounded mb-3">
        <summary class="p-3 fw-semibold">Response and validation contract</summary>
        <pre class="ai-provenance-json bg-dark text-light border-top p-3 mb-0"><code>{{ json_encode($contract, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</code></pre>
    </details>
    @endif

    <details class="border rounded">
        <summary class="p-3 fw-semibold">Complete request JSON</summary>
        <pre class="ai-provenance-json bg-dark text-light border-top p-3 mb-0"><code>{{ json_encode($body, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</code></pre>
    </details>
</div>
