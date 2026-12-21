<?php

namespace App\Models;

use App\Enums\ConnectivityMode;
use Illuminate\Database\Eloquent\Model;

class CloudAccount extends Model
{
    protected $fillable = [
        'name', 'provider', 'tenant_id', 'subscription_id', 'client_id',
        'credentials', 'settings', 'enabled', 'created_by',
        'last_discovered_at', 'discovered_resource_count',
    ];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return [
            'credentials' => 'encrypted:array',
            'settings' => 'array',
            'enabled' => 'boolean',
            'last_discovered_at' => 'datetime',
            'discovered_resource_count' => 'integer',
        ];
    }

    public function groups()
    {
        return $this->hasMany(VmGroup::class);
    }

    public function virtualMachines()
    {
        return $this->hasMany(VirtualMachine::class);
    }

    // ─── Connectivity helpers ────────────────────────────────────────

    public function getConnectivityModeAttribute(): ConnectivityMode
    {
        $mode = $this->settings['connectivity_mode'] ?? 'none';

        return ConnectivityMode::tryFrom($mode) ?? ConnectivityMode::None;
    }

    /** @return array<string, mixed> */
    public function getConnectivityConfigAttribute(): array
    {
        return $this->settings['connectivity_config'] ?? [];
    }

    /** @return array<string, mixed> */
    public function getConnectivityStateAttribute(): array
    {
        return $this->settings['connectivity_state'] ?? [];
    }

    public function setConnectivityMode(?string $mode): void
    {
        $settings = $this->settings;
        $settings['connectivity_mode'] = $mode;
        $this->settings = $settings;
    }

    /** @param array<string, mixed> $config */
    public function setConnectivityConfig(array $config): void
    {
        $settings = $this->settings;
        $settings['connectivity_config'] = $config;
        $this->settings = $settings;
    }

    /** @param array<string, mixed> $state */
    public function setConnectivityState(array $state): void
    {
        $settings = $this->settings;
        $settings['connectivity_state'] = $state;
        $this->settings = $settings;
    }

    public function supportsConnectivity(): bool
    {
        return in_array($this->provider, ['azure', 'aws', 'gcp'], true);
    }
}
