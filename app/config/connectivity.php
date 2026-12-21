<?php

return [
    /*
    |--------------------------------------------------------------------------
    | WireGuard environment peer address
    |--------------------------------------------------------------------------
    |
    | Each deployment receives a unique address within every cloud-specific
    | tunnel subnet. Leave this unset for the standard Dev/Staging/Production
    | mapping, or set it explicitly for recovery and additional environments.
    |
    */
    'wireguard_peer_octet' => env('WIREGUARD_PEER_OCTET'),
];
