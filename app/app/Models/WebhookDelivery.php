<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['webhook_id', 'event', 'payload', 'response_code', 'response_body', 'attempt', 'status', 'error', 'delivered_at'])]
class WebhookDelivery extends Model
{
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'delivered_at' => 'datetime',
        ];
    }

    public function webhook()
    {
        return $this->belongsTo(Webhook::class);
    }
}
