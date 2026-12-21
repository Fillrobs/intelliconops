<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PermissionElevation extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_REVOKED = 'revoked';

    protected $fillable = [
        'requester_user_id',
        'requested_role_id',
        'approved_by_user_id',
        'status',
        'justification',
        'duration_minutes',
        'permissions_snapshot',
        'decision_note',
        'approved_at',
        'rejected_at',
        'expires_at',
        'revoked_at',
    ];

    protected function casts(): array
    {
        return [
            'permissions_snapshot' => 'array',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function requester()
    {
        return $this->belongsTo(User::class, 'requester_user_id');
    }

    public function requestedRole()
    {
        return $this->belongsTo(Role::class, 'requested_role_id');
    }

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_APPROVED && $this->expires_at?->isFuture();
    }
}
