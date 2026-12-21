<?php

return [
    'format' => 'intelliconops-promotion',
    'version' => 1,
    'feature' => 'blueprint-promotion-v1',

    /*
    | Ed25519 keys are base64-encoded raw keys. Export needs a 32-byte seed or
    | 64-byte secret key; import needs the corresponding 32-byte public key.
    | Production fails closed unless a valid signature can be verified.
    */
    'signing_private_key' => env('PROMOTION_SIGNING_PRIVATE_KEY'),
    'signing_public_key' => env('PROMOTION_SIGNING_PUBLIC_KEY'),
    'require_signature' => filter_var(
        env('PROMOTION_REQUIRE_SIGNATURE', env('APP_ENV', 'production') === 'production'),
        FILTER_VALIDATE_BOOL,
    ),

    'lock_seconds' => (int) env('PROMOTION_LOCK_SECONDS', 300),
];
