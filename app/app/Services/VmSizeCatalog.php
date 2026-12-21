<?php

namespace App\Services;

use App\Models\CloudAccount;
use Illuminate\Support\Facades\Cache;

class VmSizeCatalog
{
    public const AZURE_SIZES = [
        'Standard_B1s',
        'Standard_B2s',
        'Standard_B2ms',
        'Standard_D2s_v3',
        'Standard_D2s_v4',
        'Standard_D2s_v5',
    ];

    public const AWS_SIZES = [
        ['name' => 't4g.nano',   'vcpus' => 2, 'memory_gb' => 0.5],
        ['name' => 't4g.micro',  'vcpus' => 2, 'memory_gb' => 1],
        ['name' => 't4g.small',  'vcpus' => 2, 'memory_gb' => 2],
        ['name' => 't4g.medium', 'vcpus' => 2, 'memory_gb' => 4],
        ['name' => 't3.nano',    'vcpus' => 2, 'memory_gb' => 0.5],
        ['name' => 't3.micro',   'vcpus' => 2, 'memory_gb' => 1],
        ['name' => 't3.small',   'vcpus' => 2, 'memory_gb' => 2],
    ];

    public const GCP_SIZES = [
        ['name' => 'e2-micro',      'vcpus' => 2,  'memory_gb' => 1],
        ['name' => 'e2-small',      'vcpus' => 2,  'memory_gb' => 2],
        ['name' => 'e2-medium',     'vcpus' => 2,  'memory_gb' => 4],
        ['name' => 'e2-standard-2', 'vcpus' => 2,  'memory_gb' => 8],
        ['name' => 'e2-standard-4', 'vcpus' => 4,  'memory_gb' => 16],
        ['name' => 'n2-standard-2', 'vcpus' => 2,  'memory_gb' => 8],
        ['name' => 'n2-standard-4', 'vcpus' => 4,  'memory_gb' => 16],
    ];

    public const MOCK_SIZES = [
        ['name' => 'sim-small',  'vcpus' => 1, 'memory_gb' => 1],
        ['name' => 'sim-medium', 'vcpus' => 2, 'memory_gb' => 4],
        ['name' => 'sim-large',  'vcpus' => 4, 'memory_gb' => 8],
    ];

    public function __construct(private readonly CloudWorker $worker) {}

    public function forAccount(CloudAccount $account, string $location, ?string $zone = null): array
    {
        $provider = $account->provider;

        if ($provider === 'aws') {
            return collect(self::AWS_SIZES)->all();
        }

        if ($provider === 'gcp') {
            return collect(self::GCP_SIZES)->all();
        }

        if ($provider === 'mock') {
            return collect(self::MOCK_SIZES)->all();
        }

        // Azure: query the worker for available sizes
        $location = strtolower($location);
        $key = implode(':', [
            'intelliconops',
            'vm-sizes',
            'v1',
            $account->id,
            $account->updated_at?->getTimestamp() ?? 0,
            $location,
            $zone ?: 'regional',
        ]);
        $discovered = Cache::remember(
            $key,
            now()->addHour(),
            fn () => $this->worker->vmSizes($account, $location, $zone),
        );
        $byName = collect($discovered)->keyBy('name');

        return collect(self::AZURE_SIZES)
            ->filter(fn (string $name) => $byName->has($name))
            ->map(fn (string $name) => $byName->get($name))
            ->values()
            ->all();
    }

    public function availableNames(CloudAccount $account, string $location, ?string $zone = null): array
    {
        return collect($this->forAccount($account, $location, $zone))->pluck('name')->all();
    }
}
