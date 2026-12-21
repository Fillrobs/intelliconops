<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['name', 'url', 'secret', 'events', 'active', 'created_by', 'description'])]
class Webhook extends Model
{
    use SoftDeletes;

    protected function casts(): array
    {
        return [
            'events' => 'array',
            'active' => 'boolean',
        ];
    }

    public function deliveries()
    {
        return $this->hasMany(WebhookDelivery::class)->latest();
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function latestDelivery()
    {
        return $this->hasOne(WebhookDelivery::class)->latestOfMany();
    }
}
