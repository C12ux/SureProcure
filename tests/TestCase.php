<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * RefreshDatabase drops every table, so refuse to start unless the suite is
     * pointed at a PostgreSQL database whose name ends in _test.
     */
    protected function refreshApplication(): void
    {
        parent::refreshApplication();

        $connection = (string) config('database.default');
        $database = (string) config("database.connections.{$connection}.database");

        if ($connection !== 'pgsql' || ! str_ends_with($database, '_test')) {
            throw new RuntimeException(
                "Refusing to run tests against '{$database}' ({$connection}). "
                .'The test database must be PostgreSQL and its name must end in _test.'
            );
        }
    }
}