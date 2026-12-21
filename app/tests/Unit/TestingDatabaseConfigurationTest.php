<?php

namespace Tests\Unit;

use Tests\TestCase;

class TestingDatabaseConfigurationTest extends TestCase
{
    public function test_the_test_suite_uses_an_isolated_in_memory_database(): void
    {
        $this->assertSame('testing', app()->environment());
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }
}
