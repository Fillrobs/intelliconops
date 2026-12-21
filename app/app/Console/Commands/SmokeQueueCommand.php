<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class SmokeQueueCommand extends Command
{
    protected $signature = 'intelliconops:smoke-queue';

    protected $description = 'Dispatch and await a harmless queue job for CI smoke tests';

    public function handle(): int
    {
        $marker = 'smoke-queue-'.Str::random(16);

        dispatch(function () use ($marker): void {
            Cache::put($marker, 'ok', 60);
        });

        $deadline = time() + 30;
        while (time() < $deadline) {
            if (Cache::get($marker) === 'ok') {
                $this->info('Queue smoke job completed.');

                return self::SUCCESS;
            }
            sleep(1);
        }

        $this->error('Queue smoke job did not complete within 30 seconds.');

        return self::FAILURE;
    }
}
