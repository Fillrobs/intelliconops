<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Refuse to run against a shared PostgreSQL database. RefreshDatabase
     * resets whatever database is effectively configured, so any PostgreSQL
     * test database must be an isolated one whose name ends in `_test`.
     */
    protected function setUp(): void
    {
        $this->refreshApplication();

        if (config('database.default') === 'pgsql') {
            $database = (string) config('database.connections.pgsql.database');

            if (! str_ends_with($database, '_test')) {
                self::fail(sprintf(
                    'Refusing to run tests against PostgreSQL database "%s": only isolated databases named *_test are allowed. '
                    .'Use phpunit.pgsql.xml and create the throwaway database first.',
                    $database,
                ));
            }
        }

        parent::setUp();
    }
}
