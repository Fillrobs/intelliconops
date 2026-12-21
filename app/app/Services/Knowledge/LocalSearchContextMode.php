<?php

namespace App\Services\Knowledge;

use App\Services\Knowledge\Embedding\EmbeddingGenerationRegistry;
use App\Services\Knowledge\Embedding\EmbeddingRolloutScope;
use App\Services\Knowledge\Embedding\EmbeddingRolloutScopeException;
use App\Services\Knowledge\Embedding\Storage\EmbeddingStorageInterface;
use Illuminate\Http\Request;
use InvalidArgumentException;

class LocalSearchContextMode
{
    public const SESSION_KEY = 'local_search_context_mode';

    public function __construct(
        private readonly EmbeddingGenerationRegistry $generationRegistry,
        private readonly EmbeddingRolloutScope $rolloutScope,
        private readonly EmbeddingStorageInterface $embeddingStorage,
    ) {}

    public function configuredMode(): string
    {
        return (bool) config('knowledge-embedding.hybrid_enabled', false) ? 'hybrid' : 'lexical';
    }

    public function currentMode(Request $request): string
    {
        return $this->override($request) ?? $this->configuredMode();
    }

    public function override(?Request $request = null): ?string
    {
        if (! app()->environment('local')) {
            return null;
        }

        $request ??= request();
        if (! $request->hasSession()) {
            return null;
        }

        $mode = $request->session()->get(self::SESSION_KEY);

        return in_array($mode, ['lexical', 'hybrid'], true) ? $mode : null;
    }

    public function setForSession(Request $request, ?string $mode): void
    {
        abort_unless(app()->environment('local'), 404);

        if ($mode === null) {
            $request->session()->forget(self::SESSION_KEY);

            return;
        }

        if (! in_array($mode, ['lexical', 'hybrid'], true)) {
            throw new InvalidArgumentException('Unsupported local Search Context mode.');
        }

        $request->session()->put(self::SESSION_KEY, $mode);
    }

    /**
     * @return array{ready: bool, blockers: array<int, string>, generation: array<string, mixed>|null}
     */
    public function hybridReadiness(): array
    {
        $blockers = [];
        $generation = null;

        if (! (bool) config('knowledge-retrieval.query_service_enabled', false)) {
            $blockers[] = 'The Phase 3 query service is disabled.';
        }
        if (! $this->generationRegistry->enabled()) {
            $blockers[] = 'Embedding retrieval is disabled.';
        }

        try {
            if ($this->rolloutScope->queryOverlayGroupIds([]) === null) {
                $blockers[] = 'The global embedding rollout scope is not enabled.';
            }
        } catch (EmbeddingRolloutScopeException) {
            $blockers[] = 'The embedding rollout scope configuration is invalid.';
        }

        try {
            $generation = $this->generationRegistry->active();
        } catch (InvalidArgumentException) {
            $blockers[] = 'The active embedding generation is not valid.';
        }

        if (! $this->embeddingStorage->available()) {
            $blockers[] = 'PostgreSQL vector storage is unavailable.';
        }

        return [
            'ready' => $blockers === [],
            'blockers' => $blockers,
            'generation' => $generation,
        ];
    }
}
