<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CostLineItem extends Model
{
    protected $fillable = [
        'cloud_account_id', 'usage_date', 'service_name', 'service_category',
        'resource_id', 'resource_name', 'resource_group', 'region',
        'meter', 'unit_of_measure', 'quantity', 'cost_usd', 'currency', 'tags',
    ];

    protected function casts(): array
    {
        return [
            'usage_date' => 'date',
            'quantity' => 'float',
            'cost_usd' => 'float',
            'tags' => 'array',
        ];
    }

    public function cloudAccount()
    {
        return $this->belongsTo(CloudAccount::class);
    }

    public function scopeForAccount($query, int $cloudAccountId)
    {
        return $query->where('cloud_account_id', $cloudAccountId);
    }

    public function scopeBetween($query, string $from, string $to)
    {
        return $query->whereBetween('usage_date', [$from, $to]);
    }
}
