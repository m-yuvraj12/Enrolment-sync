<?php

declare(strict_types=1);

namespace EnrolmentSync;

use EnrolmentSync\Exception\DatabaseException;
use PDO;
use PDOException;

final class Database
{
    public static function connect(Config $config): PDO
    {
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $config->dbHost, $config->dbPort, $config->dbName);
        try {
            $pdo = new PDO($dsn, $config->dbUser, $config->dbPassword, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_STRINGIFY_FETCHES => false,
            ]);
            // Every timestamp we read or write is UTC, whatever the server default is.
            $pdo->exec("SET TIME ZONE 'UTC'");
        } catch (PDOException $e) {
            // The PDO message can echo connection details; keep ours generic.
            throw new DatabaseException(sprintf(
                'Cannot connect to PostgreSQL at %s:%d (database "%s", user "%s"): %s',
                $config->dbHost,
                $config->dbPort,
                $config->dbName,
                $config->dbUser,
                self::cleanMessage($e),
            ), 0, $e);
        }

        return $pdo;
    }

    public static function cleanMessage(PDOException $e): string
    {
        $msg = preg_replace('/^SQLSTATE\[[^\]]+\]:?\s*(\[\d+\]\s*)?([A-Za-z ]+:\s*)?(\d+\s+)?/', '', $e->getMessage()) ?? $e->getMessage();

        return trim(explode("\n", $msg)[0]);
    }
}
