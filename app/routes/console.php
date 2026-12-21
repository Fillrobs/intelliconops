<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('intelliconops:discover-azure --all')
    ->hourly()
    ->withoutOverlapping(30)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/discovery.log'));

Schedule::command('intelliconops:detect-drift --all')
    ->everyThirtyMinutes()
    ->withoutOverlapping(15)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/drift.log'));

Schedule::command('intelliconops:detect-orphans')
    ->hourly()
    ->withoutOverlapping(30)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/orphans.log'));

Schedule::command('intelliconops:backup create')
    ->dailyAt('02:30')
    ->withoutOverlapping(120)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/backups.log'));

Schedule::command('intelliconops:backup prune')
    ->dailyAt('03:00')
    ->withoutOverlapping(10)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/backups.log'));

Schedule::command('intelliconops:prune-ai-day2-artifacts')
    ->dailyAt('03:15')
    ->withoutOverlapping(10)
    ->appendOutputTo(storage_path('logs/ai-day2-artifacts.log'));

Schedule::command('intelliconops:check-leases')
    ->dailyAt('08:00')
    ->withoutOverlapping(10)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/leases.log'));

Schedule::command('intelliconops:evaluate-schedules')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/schedules.log'));

Schedule::command('intelliconops:expire-elevations')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->appendOutputTo(storage_path('logs/elevations.log'));

Schedule::command('intelliconops:process-workflow-recovery')
    ->everyMinute()
    ->withoutOverlapping(5)
    ->appendOutputTo(storage_path('logs/workflow-recovery.log'));

Schedule::command('intelliconops:reconcile-compositions')
    ->everyFiveMinutes()
    ->withoutOverlapping(5)
    ->appendOutputTo(storage_path('logs/composition-reconcile.log'));

Schedule::command('intelliconops:import-costs')
    ->dailyAt('06:00')
    ->withoutOverlapping(120)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/costs.log'));
