<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VmSchedule extends Model
{
    protected $fillable = [
        'virtual_machine_id', 'action', 'time', 'days',
        'timezone', 'enabled', 'last_triggered_at',
    ];

    protected function casts(): array
    {
        return [
            'days' => 'array',
            'enabled' => 'boolean',
            'last_triggered_at' => 'datetime',
        ];
    }

    public function virtualMachine()
    {
        return $this->belongsTo(VirtualMachine::class);
    }

    /**
     * Check whether this schedule should trigger right now.
     */
    public function shouldTrigger(): bool
    {
        if (! $this->enabled) {
            return false;
        }

        $now = now($this->timezone);
        $expectedTime = $this->time.':00';
        $currentTime = $now->format('H:i');

        // Check time matches (±1 minute window to account for scheduler drift)
        if ($currentTime !== $expectedTime && $currentTime !== $now->copy()->subMinute()->format('H:i')) {
            return false;
        }

        // Check day of week
        $dayOfWeek = (int) $now->format('N'); // 1=Mon, 7=Sun
        if (! in_array($dayOfWeek, $this->days ?? [], true)) {
            return false;
        }

        // Don't re-trigger within the same hour
        if ($this->last_triggered_at && $this->last_triggered_at->diffInHours($now) < 1) {
            return false;
        }

        return true;
    }

    public function getDaysLabelAttribute(): string
    {
        $names = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
        $short = array_map(fn ($d) => $names[$d] ?? '?', $this->days ?? []);

        return implode(', ', $short);
    }

    public function getScheduleLabelAttribute(): string
    {
        return ucfirst($this->action).' at '.$this->time.' on '.$this->days_label;
    }
}
