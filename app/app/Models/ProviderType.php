<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProviderType extends Model
{
    protected $fillable = ['key', 'name', 'category', 'description', 'icon', 'driver', 'status', 'capabilities', 'sort_order'];

    protected function casts(): array
    {
        return ['capabilities' => 'array'];
    }

    public function cloudTargets()
    {
        return $this->hasMany(CloudTarget::class);
    }

    public function isAvailable(): bool
    {
        return in_array($this->status, ['available', 'beta'], true);
    }

    public function statusBadge(): string
    {
        return match ($this->status) {
            'available' => 'success',
            'beta' => 'warning',
            default => 'secondary',
        };
    }

    public function categoryLabel(): string
    {
        return match ($this->category) {
            'public_cloud' => 'Public Cloud',
            'virtualisation' => 'Virtualisation',
            'private_cloud' => 'Private Cloud',
            default => ucfirst($this->category),
        };
    }
}
