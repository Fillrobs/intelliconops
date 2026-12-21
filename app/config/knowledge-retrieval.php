<?php

return [
    // Changing deterministic chunk output requires a new version. Existing
    // versions remain addressable so historic citations can be reconstructed.
    'chunker_version' => '1.0.0',
    'max_chunk_tokens' => 600,
    'overlap_tokens' => 60,

    // Phase 2 lexical query contract. The legacy retriever remains available
    // until this version passes the fixed evaluation and production gates.
    'retriever_version' => '2.0.0-phase2',
    'semantic_retriever_version' => '3.0.0-phase3-semantic',
    'hybrid_retriever_version' => '3.0.0-phase3-hybrid',
    'configuration_version' => '3.5.0',
    'query_service_enabled' => (bool) env('KNOWLEDGE_QUERY_SERVICE_ENABLED', false),
    'max_candidates' => 50,
    'max_results' => 5,
    'max_chunks_per_source' => 2,
    'characters_per_chunk' => 3000,
    'context_characters' => 12000,
    'rrf' => [
        'constant' => 60,
    ],
];
