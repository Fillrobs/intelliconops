<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['user_id', 'event_type', 'email', 'in_app'])]
class UserNotificationPreference extends Model
{
    protected function casts(): array
    {
        return [
            'email' => 'boolean',
            'in_app' => 'boolean',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Get preferences for a user, creating defaults if none exist.
     */
    public static function forUser(User $user, string $eventType): self
    {
        return static::firstOrCreate(
            ['user_id' => $user->id, 'event_type' => $eventType],
            ['email' => true, 'in_app' => true]
        );
    }

    /**
     * Check if in-app notification is enabled for a given event.
     */
    public static function wantsInApp(User $user, string $eventType): bool
    {
        return static::forUser($user, $eventType)->in_app;
    }

    /**
     * Check if email notification is enabled for a given event.
     */
    public static function wantsEmail(User $user, string $eventType): bool
    {
        return static::forUser($user, $eventType)->email;
    }
}
