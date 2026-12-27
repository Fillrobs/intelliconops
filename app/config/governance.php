<?php

return [
    'worker_signing_key' => env('INTELLICONOPS_GOVERNANCE_SIGNING_KEY'),
    'grant_ttl_seconds' => 60,
    'release_ttl_minutes' => (int) env('INTELLICONOPS_BLUEPRINT_RELEASE_TTL_MINUTES', 1440),
    'require_approved_versions' => (bool) env('INTELLICONOPS_REQUIRE_BLUEPRINT_APPROVAL', false),
];
