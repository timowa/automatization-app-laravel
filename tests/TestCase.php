<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\File;
use PDO;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $receipts = sys_get_temp_dir().'/ok-receipts-'.bin2hex(random_bytes(12));
        config(['services.ok.receipt_path' => $receipts]);
        $this->beforeApplicationDestroyed(static function () use ($receipts): void {
            File::deleteDirectory($receipts);
        });
    }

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
