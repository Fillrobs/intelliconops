<?php

/*
 * Phase 3 embedding generation registry and destination rules (ADR 0003).
 *
 * A "generation" pins the model identity, immutable revision, dimension and
 * distance metric a stored vector belongs to. Vectors from incompatible
 * generations must never be compared. Changing a model or revision means a
 * new generation and a re-embed; it must not mutate existing rows.
 *
 * Defaults are disabled and deterministic (CI fixtures only). Production may
 * select only a pinned Ollama generation served from owner-controlled
 * infrastructure: the local Compose service, or a dedicated embedding host
 * reached by its private address (ADR 0003 remote-host amendment).
 */
return [
    'enabled' => (bool) env('KNOWLEDGE_EMBEDDING_ENABLED', false),
    'hybrid_enabled' => (bool) env('KNOWLEDGE_HYBRID_ENABLED', false),
    'rollout_scopes' => (string) env('KNOWLEDGE_EMBEDDING_ROLLOUT_SCOPES', ''),

    'active_generation' => env('KNOWLEDGE_EMBEDDING_GENERATION', 'fixture-v1'),

    'storage' => [
        'tablespace' => env('KNOWLEDGE_EMBEDDING_TABLESPACE'),
    ],

    'ollama' => [
        'base_url' => env('KNOWLEDGE_OLLAMA_BASE_URL', 'http://ollama-embeddings:11434'),
        'connect_timeout_seconds' => (int) env('KNOWLEDGE_OLLAMA_CONNECT_TIMEOUT', 2),
        'timeout_seconds' => (int) env('KNOWLEDGE_OLLAMA_TIMEOUT', 20),
    ],

    'circuit' => [
        'failure_threshold' => (int) env('KNOWLEDGE_EMBEDDING_CIRCUIT_FAILURES', 3),
        'cooldown_seconds' => (int) env('KNOWLEDGE_EMBEDDING_CIRCUIT_COOLDOWN', 30),
    ],

    'preprocessing_profiles' => [
        'fixture-lowercase-token-v1' => [
            'document' => '',
            'query' => '',
        ],
        'nomic-embed-text-search-v1' => [
            'document' => 'search_document: ',
            'query' => 'search_query: ',
        ],
    ],

    'worker' => [
        'lease_seconds' => (int) env('KNOWLEDGE_EMBEDDING_LEASE_SECONDS', 300),
        'max_attempts' => (int) env('KNOWLEDGE_EMBEDDING_MAX_ATTEMPTS', 3),
        'retry_backoff_seconds' => (int) env('KNOWLEDGE_EMBEDDING_RETRY_BACKOFF', 60),
    ],

    'generations' => [
        'fixture-v1' => [
            'driver' => env('KNOWLEDGE_EMBEDDING_DRIVER', 'deterministic'),
            'model' => env('KNOWLEDGE_EMBEDDING_MODEL', 'deterministic-token-hash'),
            'model_revision' => env('KNOWLEDGE_EMBEDDING_MODEL_REVISION', 'fixture-v1'),
            'dimensions' => (int) env('KNOWLEDGE_EMBEDDING_DIMENSIONS', 768),
            'distance' => env('KNOWLEDGE_EMBEDDING_DISTANCE', 'cosine'),
            'preprocessing_profile' => env('KNOWLEDGE_EMBEDDING_PREPROCESSING', 'fixture-lowercase-token-v1'),
            'eligibility_policy_version' => '1.0.0',
            'normalisation' => 'l2',
            // The deterministic provider proves control flow, not semantic
            // quality, so its test generation deliberately accepts the full
            // cosine-distance range. Tests override this to exercise no-match.
            'max_distance' => 2.0,
        ],
        'nomic-embed-text-v1.5-0a109f42' => [
            'driver' => 'ollama',
            'model' => 'nomic-embed-text:v1.5',
            'model_revision' => 'sha256:0a109f422b47e3a30ba2b10eca18548e944e8a23073ee3f3e947efcf3c45e59f',
            'dimensions' => 768,
            'distance' => 'cosine',
            'preprocessing_profile' => 'nomic-embed-text-search-v1',
            'eligibility_policy_version' => '1.0.0',
            'normalisation' => 'l2',
            // Calibrated against the synthetic Phase 3 development cases.
            // A new model/preprocessing generation must recalibrate this.
            'max_distance' => 0.49,
        ],
    ],

    /*
     * Destination eligibility (ADR 0003 decision table). Unknown or unlisted
     * classifications are denied by default (fail closed).
     */
    'eligibility' => [
        'policy_version' => '1.0.0',
        'permitted' => ['public', 'approved_internal'],
        'denied' => ['confidential', 'restricted', 'draft', 'unapproved', 'unknown'],
        'unknown_is_denied' => true,
        'max_query_characters' => 4000,
    ],
];
