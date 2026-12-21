<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PostgresTestConnectionGuardTest extends TestCase
{
    /**
     * Independently verifies the effective test connection before any
     * PostgreSQL RefreshDatabase run, per docs/PHASE2_TEST_PLAN.md step 1.
     * Deliberately avoids RefreshDatabase so it is safe to run first.
     */
    public function test_effective_postgres_connection_targets_an_isolated_database(): void
    {
        if (config('database.default') !== 'pgsql') {
            $this->markTestSkipped('Only relevant for the PostgreSQL test configuration.');
        }

        $this->assertSame('pgsql', DB::connection()->getDriverName());

        // Real server round-trip: proves the effective connection, not just config.
        $effective = DB::connection()->selectOne('select current_database() as db')->db;

        $this->assertSame(DB::connection()->getDatabaseName(), $effective);
        $this->assertStringEndsWith(
            '_test',
            $effective,
            'PostgreSQL tests must target an isolated *_test database.',
        );
    }
}
