<?php

namespace App\Support;

final class DeploymentAppearance
{
    /** @return array{environment: string, favicon: string} */
    public static function forHost(string $host): array
    {
        $environment = match (true) {
            strtolower($host) === 'app.intelliconops.com' => 'production',
            strtolower($host) === 'staging.intelliconops.test', str_starts_with(strtolower($host), 'staging.') => 'staging',
            default => 'development',
        };

        return [
            'environment' => $environment,
            'favicon' => match ($environment) {
                'production' => 'favicon.svg',
                'staging' => 'favicon-staging.svg',
                default => 'favicon-development.svg',
            },
        ];
    }
}
