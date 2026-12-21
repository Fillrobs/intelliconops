<?php

namespace App\Support;

class ProviderStatus
{
    /**
     * Map a provider's raw instance/power state to the canonical
     * IntelliconOps VM status used across the inventory.
     */
    public static function normalize(string $provider, string $status): string
    {
        $status = strtolower(trim($status));

        if ($provider === 'aws') {
            return match ($status) {
                'running' => 'running',
                'pending' => 'starting',
                'stopping', 'shutting-down' => 'stopping',
                'stopped' => 'stopped',
                'terminated' => 'terminated',
                default => $status,
            };
        }

        return match ($status) {
            'running' => 'running',
            'starting' => 'starting',
            'stopping' => 'stopping',
            'deallocated', 'stopped' => 'stopped',
            default => $status,
        };
    }
}
