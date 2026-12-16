<?php

declare(strict_types=1);

namespace Tests;

use EnrolmentSync\Import\ImportOptions;
use EnrolmentSync\Import\ImportReport;

/** @return array{ImportReport, array<int,string>} report and "action:reason" keyed by data row */
function dry(\EnrolmentSync\Import\ImportService $svc, string $csv, ?ImportOptions $o = null): array
{
    $rows = [];
    $report = $svc->dryRun(tempFile($csv), $o ?? new ImportOptions(), function (array $r) use (&$rows): void {
        $rows[$r['line']] = $r['action'] . ':' . $r['reason'];
    });

    return [$report, $rows];
}

/** @return array{ImportReport, array<int,string>} */
function apply(\EnrolmentSync\Import\ImportService $svc, string $csv, ?ImportOptions $o = null): array
{
    $rows = [];
    $report = $svc->apply(tempFile($csv), $o ?? new ImportOptions(), function (array $r) use (&$rows): void {
        $rows[$r['line']] = $r['action'] . ':' . $r['reason'];
    });

    return [$report, $rows];
}

function count_rows(\PDO $pdo, string $table): int
{
    return (int) $pdo->query("SELECT count(*) FROM $table")->fetchColumn();
}
