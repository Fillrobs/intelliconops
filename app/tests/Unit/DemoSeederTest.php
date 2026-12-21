<?php

namespace Tests\Unit;

use Database\Seeders\DemoSeeder;
use RuntimeException;
use Tests\TestCase;

class DemoSeederTest extends TestCase
{
    public function test_demo_seeding_requires_an_explicit_password(): void
    {
        $original = getenv('SEED_PASSWORD');
        $originalEnv = $_ENV['SEED_PASSWORD'] ?? null;
        $originalServer = $_SERVER['SEED_PASSWORD'] ?? null;

        putenv('SEED_PASSWORD');
        unset($_ENV['SEED_PASSWORD'], $_SERVER['SEED_PASSWORD']);

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Set a unique SEED_PASSWORD');

            (new DemoSeeder)->run();
        } finally {
            if ($original === false) {
                putenv('SEED_PASSWORD');
            } else {
                putenv("SEED_PASSWORD={$original}");
            }

            if ($originalEnv === null) {
                unset($_ENV['SEED_PASSWORD']);
            } else {
                $_ENV['SEED_PASSWORD'] = $originalEnv;
            }

            if ($originalServer === null) {
                unset($_SERVER['SEED_PASSWORD']);
            } else {
                $_SERVER['SEED_PASSWORD'] = $originalServer;
            }
        }
    }
}
