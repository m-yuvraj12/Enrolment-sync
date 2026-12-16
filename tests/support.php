<?php

declare(strict_types=1);

namespace Tests;

use EnrolmentSync\Config;
use EnrolmentSync\Database;
use EnrolmentSync\Import\ImportService;
use PDO;

/**
 * Integration tests need PostgreSQL. They run against TEST_DB_NAME (default sync_test), which is created
 * if missing and wiped before each test. Refuses any database whose name does not contain "test".
 */
function testConfig(): Config
{
    $base = Config::fromEnv();
    $name = getenv('TEST_DB_NAME') ?: 'sync_test';
    if (!str_contains($name, 'test')) {
        throw new \RuntimeException('Refusing to run tests against a database whose name does not contain "test".');
    }

    return $base->withDatabase($name);
}

function db(): PDO
{
    static $ready = false;
    $config = testConfig();
    if (!$ready) {
        try {
            $admin = Database::connect($config->withDatabase('postgres'));
        } catch (\Throwable $e) {
            throw new SkipTest('PostgreSQL not reachable: ' . $e->getMessage());
        }
        $exists = $admin->prepare('SELECT 1 FROM pg_database WHERE datname = ?');
        $exists->execute([$config->dbName]);
        if (!$exists->fetchColumn()) {
            $admin->exec('CREATE DATABASE ' . preg_replace('/[^a-z0-9_]/i', '', $config->dbName));
        }
        $ready = true;
    }

    return Database::connect($config);
}

/** Fresh, empty database (no tables at all). */
function emptyDb(): PDO
{
    $pdo = db();
    $pdo->exec('DROP SCHEMA public CASCADE; CREATE SCHEMA public');

    return $pdo;
}

function service(?PDO $pdo = null): ImportService
{
    $config = testConfig();

    return new ImportService($pdo ?? db(), $config);
}

/** @return array<int,array{action:string,reason:string}> keyed by data row number */
function outcomes(\EnrolmentSync\Import\ImportReport $report): array
{
    return $report->rows;
}
