<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Backup Storage Disk
    |--------------------------------------------------------------------------
    |
    | The Laravel filesystem disk where encrypted backups are stored.
    | Use 'local' for on-server storage or 's3' for cloud object storage.
    |
    */

    'disk' => env('BACKUP_DISK', 'backups'),

    /*
    |--------------------------------------------------------------------------
    | Retention Days
    |--------------------------------------------------------------------------
    |
    | Number of days to retain backups before automatic pruning.
    | Set to 0 to disable automatic pruning.
    |
    */

    'retention_days' => (int) env('BACKUP_RETENTION_DAYS', 7),

    /*
    |--------------------------------------------------------------------------
    | Verify After Create
    |--------------------------------------------------------------------------
    |
    | Automatically verify backup integrity (decrypt + structure check)
    | immediately after creation.
    |
    */

    'verify_after_create' => (bool) env('BACKUP_VERIFY_AFTER_CREATE', true),

];
