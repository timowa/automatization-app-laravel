<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use PDO;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    public function createApplication()
    {
        $app = parent::createApplication();
        $connection = $app['db']->connection();
        if (! $app->environment('testing') || $connection->getDriverName() !== 'sqlite'
            || $connection->getDatabaseName() !== ':memory:') {
            throw new RuntimeException('Tests require an isolated SQLite memory database.');
        }

        $pdo = $connection->getPdo();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite'
            || $pdo->query('PRAGMA database_list')->fetchAll(PDO::FETCH_COLUMN, 2) !== ['']) {
            throw new RuntimeException('The test database connection is not isolated.');
        }

        return $app;
    }
}
