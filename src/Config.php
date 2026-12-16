<?php

declare(strict_types=1);

namespace EnrolmentSync;

/**
 * All settings come from the environment; nothing is hard-coded except
 * harmless defaults for local development.
 */
final class Config
{
    public function __construct(
        public readonly string $dbHost = 'localhost',
        public readonly int $dbPort = 5432,
        public readonly string $dbName = 'sync',
        public readonly string $dbUser = 'sync',
        public readonly string $dbPassword = '',
        public readonly string $storageDir = '',
        public readonly int $maxPrunePercent = 25,
        public readonly int $previewTtlHours = 24,
        public readonly string $timezone = 'Pacific/Auckland',
    ) {
    }

    public static function fromEnv(?array $env = null): self
    {
        $env ??= array_merge($_ENV, getenv());
        $get = static fn(string $k, string $d): string => isset($env[$k]) && $env[$k] !== '' ? (string) $env[$k] : $d;
        $root = dirname(__DIR__);
        $storage = $get('SYNC_STORAGE_DIR', 'var');
        if ($storage[0] !== '/') {
            $storage = $root . '/' . $storage;
        }

        return new self(
            $get('DB_HOST', 'localhost'),
            (int) $get('DB_PORT', '5432'),
            $get('DB_NAME', 'sync'),
            $get('DB_USER', 'sync'),
            $get('DB_PASSWORD', ''),
            $storage,
            max(0, min(100, (int) $get('SYNC_MAX_PRUNE_PERCENT', '25'))),
            max(1, (int) $get('SYNC_PREVIEW_TTL_HOURS', '24')),
            $get('SYNC_TIMEZONE', 'Pacific/Auckland'),
        );
    }

    public function withDatabase(string $name): self
    {
        return new self(
            $this->dbHost,
            $this->dbPort,
            $name,
            $this->dbUser,
            $this->dbPassword,
            $this->storageDir,
            $this->maxPrunePercent,
            $this->previewTtlHours,
            $this->timezone,
        );
    }
}
