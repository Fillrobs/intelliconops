<?php

namespace App\Console\Commands;

use App\Models\Notification;
use App\Models\PermissionElevation;
use App\Support\Audit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ExpirePermissionElevations extends Command
{
    protected $signature = 'intelliconops:expire-elevations';

    protected $description = 'Expire approved JIT permission elevations whose access window has ended';

    public function handle(): int
    {
        $expired = 0;

        PermissionElevation::query()
            ->where('status', PermissionElevation::STATUS_APPROVED)
            ->where('expires_at', '<=', now())
            ->orderBy('id')
            ->each(function (PermissionElevation $elevation) use (&$expired) {
                $changed = DB::transaction(function () use ($elevation) {
                    $locked = PermissionElevation::whereKey($elevation->id)->lockForUpdate()->first();
                    if (! $locked || $locked->status !== PermissionElevation::STATUS_APPROVED || $locked->expires_at?->isFuture()) {
                        return false;
                    }

                    $locked->update(['status' => PermissionElevation::STATUS_EXPIRED]);
                    Audit::record('elevation.expired', $locked, ['status' => PermissionElevation::STATUS_APPROVED], ['status' => PermissionElevation::STATUS_EXPIRED]);

                    return true;
                });

                if ($changed) {
                    $expired++;
                    Notification::create([
                        'user_id' => $elevation->requester_user_id,
                        'type' => 'elevation.expired',
                        'level' => 'info',
                        'subject' => 'Temporary access expired',
                        'body' => 'Your temporary permission elevation has expired.',
                        'context' => ['elevation_id' => $elevation->id],
                        'action_url' => route('elevations.index'),
                    ]);
                }
            });

        $this->info("Expired {$expired} permission elevation(s).");

        return self::SUCCESS;
    }
}
