<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Config;
use EnrolmentSync\Csv\CsvReader;
use EnrolmentSync\Database;
use EnrolmentSync\Exception\BusyException;
use EnrolmentSync\Exception\DatabaseException;
use EnrolmentSync\Exception\FileException;
use EnrolmentSync\Exception\NotFoundException;
use EnrolmentSync\Exception\PruneBlockedException;
use EnrolmentSync\Schema;
use EnrolmentSync\Validation\RowValidator;
use PDO;
use PDOException;

/**
 * The import core shared by the CLI, the HTTP API and the MCP server.
 *
 * Flow: parse + validate in PHP (streaming) -> stage rows in import_rows -> classify with set-based SQL
 * -> (apply) upsert/prune inside one transaction guarded by an advisory lock.
 * PHP never holds more than one chunk of rows, so memory stays flat for very large files.
 */
final class ImportService
{
    /** Only one import may write at a time. */
    private const IMPORT_LOCK = 7243002;
    private const CHUNK = 500;
    private const PAGE = 2000;

    private readonly RowValidator $validator;

    public function __construct(private readonly PDO $pdo, private readonly Config $config)
    {
        $this->validator = new RowValidator($config->timezone);
    }

    // ------------------------------------------------------------------ public API

    /**
     * Classify every row against the database without leaving any trace: everything,
     * including the scratch tables, happens in a transaction that is rolled back.
     *
     * @param callable(array<string,mixed>):void|null $onRow called for every row, in file order
     */
    public function dryRun(string $path, ImportOptions $options, ?callable $onRow = null): ImportReport
    {
        return $this->guard(function () use ($path, $options, $onRow): ImportReport {
            $batch = self::uuid();
            $this->pdo->beginTransaction();
            try {
                Schema::ensure($this->pdo);
                $stage = $this->stage($batch, $path);
                $this->classify($batch);
                $report = $this->buildReport($batch, $stage, $options);
                if ($onRow !== null) {
                    foreach ($this->iterateRows($batch) as $row) {
                        $onRow($row);
                    }
                }

                return $report;
            } finally {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
            }
        });
    }

    /**
     * Write the file to the database. Rows are re-classified inside the transaction, under the import lock,
     * so the result reflects the database as it is now rather than as it was when anyone looked at a preview.
     *
     * @param callable(array<string,mixed>):void|null $onRow
     */
    public function apply(string $path, ImportOptions $options, ?callable $onRow = null): ImportReport
    {
        return $this->guard(function () use ($path, $options, $onRow): ImportReport {
            Schema::ensure($this->pdo);
            $batch = self::uuid();
            try {
                $stage = $this->stageCommitted($batch, $path);
                $report = $this->commitBatch($batch, $stage, $options);
                if ($onRow !== null) {
                    foreach ($this->iterateRows($batch) as $row) {
                        $onRow($row);
                    }
                }

                return $report;
            } finally {
                $this->deleteBatchRows($batch);
            }
        });
    }

    /**
     * Persist a preview so a UI can page and filter it. The file is kept in storage so the same
     * bytes can be applied later. Nothing in people/enrolments changes.
     */
    public function createPreview(string $tmpPath, string $originalName, ImportOptions $options): ImportReport
    {
        return $this->guard(function () use ($tmpPath, $originalName, $options): ImportReport {
            Schema::ensure($this->pdo);
            $this->purgeExpired();
            $batch = self::uuid();
            $dir = $this->config->storageDir . '/uploads';
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new FileException('Cannot create upload directory: ' . $dir);
            }
            $stored = $dir . '/' . $batch . '.csv';
            if (!@copy($tmpPath, $stored)) {
                throw new FileException('Cannot store the uploaded file.');
            }
            try {
                $stage = $this->stageCommitted($batch, $stored);
                $this->pdo->beginTransaction();
                try {
                    $this->classify($batch);
                    $report = $this->buildReport($batch, $stage, $options);
                    $this->pdo->prepare(
                        'INSERT INTO import_batches (id, filename, stored_path, sha256, header, prune, summary)
                         VALUES (?, ?, ?, ?, ?::jsonb, ?, ?::jsonb)',
                    )->execute([
                        $batch,
                        mb_substr($originalName, 0, 255),
                        $stored,
                        hash_file('sha256', $stored),
                        json_encode($stage['header']),
                        $options->prune ? 't' : 'f',
                        json_encode($report->toArray()),
                    ]);
                    $this->pdo->commit();
                } catch (\Throwable $e) {
                    if ($this->pdo->inTransaction()) {
                        $this->pdo->rollBack();
                    }
                    throw $e;
                }

                return $report;
            } catch (\Throwable $e) {
                $this->deleteBatchRows($batch);
                @unlink($stored);
                throw $e;
            }
        });
    }

    /** @return array<string,mixed> */
    public function getPreview(string $id): array
    {
        return $this->guard(function () use ($id): array {
            $b = $this->batch($id);

            return ['filename' => $b['filename'], 'created_at' => $b['created_at']] + json_decode($b['summary'], true, 512, JSON_THROW_ON_ERROR);
        });
    }

    /**
     * @param array{action?:string,reason?:string,q?:string} $filters
     * @return array{total:int,rows:list<array<string,mixed>>}
     */
    public function previewRows(string $id, array $filters, int $limit, int $offset): array
    {
        return $this->guard(function () use ($id, $filters, $limit, $offset): array {
            $this->batch($id);
            [$where, $params] = $this->filterSql($id, $filters);
            $count = $this->pdo->prepare("SELECT count(*) FROM import_rows WHERE $where");
            $count->execute($params);
            $total = (int) $count->fetchColumn();
            $limit = max(1, min(500, $limit));
            $stmt = $this->pdo->prepare(
                "SELECT line, file_line, action, reason, detail, email, first_name, last_name, course_code, role, status,
                        to_char(starts_at, 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS starts_at,
                        to_char(ends_at, 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS ends_at,
                        to_char(source_updated_at, 'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"') AS source_updated_at, raw
                 FROM import_rows WHERE $where ORDER BY line LIMIT $limit OFFSET " . max(0, $offset),
            );
            $stmt->execute($params);
            $rows = $stmt->fetchAll();
            foreach ($rows as &$r) {
                $r['raw'] = json_decode((string) $r['raw'], true);
            }

            return ['total' => $total, 'rows' => $rows];
        });
    }

    /** Rows that need a human: skipped and conflicting rows with their original fields. @return \Generator<int,array<string,mixed>> */
    public function rejects(string $id): \Generator
    {
        $this->batch($id);
        $after = 0;
        while (true) {
            $stmt = $this->pdo->prepare(
                "SELECT line, file_line, action, reason, detail, raw FROM import_rows
                 WHERE batch_id = ? AND action IN ('skip','conflict') AND line > ? ORDER BY line LIMIT " . self::PAGE,
            );
            $stmt->execute([$id, $after]);
            $rows = $stmt->fetchAll();
            if ($rows === []) {
                return;
            }
            foreach ($rows as $r) {
                $after = (int) $r['line'];
                $r['raw'] = json_decode((string) $r['raw'], true);
                yield $r;
            }
        }
    }

    /** @return list<string> */
    public function previewHeader(string $id): array
    {
        return json_decode($this->batch($id)['header'], true) ?: [];
    }

    public function applyPreview(string $id, bool $allowLargePrune = false): ImportReport
    {
        $b = $this->guard(fn() => $this->batch($id));
        if (!is_file($b['stored_path'])) {
            throw new NotFoundException('The uploaded file for this preview has expired; upload it again.');
        }
        if (hash_file('sha256', $b['stored_path']) !== $b['sha256']) {
            throw new FileException('The stored file no longer matches the previewed file.');
        }

        return $this->apply($b['stored_path'], new ImportOptions((bool) $b['prune'], $allowLargePrune));
    }

    public function purgeExpired(): void
    {
        $stmt = $this->pdo->prepare(
            "DELETE FROM import_batches WHERE created_at < now() - make_interval(hours => ?) RETURNING id, stored_path",
        );
        $stmt->execute([$this->config->previewTtlHours]);
        foreach ($stmt->fetchAll() as $old) {
            $this->deleteBatchRows((string) $old['id']);
            @unlink((string) $old['stored_path']);
        }
        // Scratch rows left by runs that died before cleaning up (previews are protected by import_batches).
        $this->pdo->prepare(
            'DELETE FROM import_rows r WHERE r.staged_at < now() - make_interval(hours => ?)
             AND NOT EXISTS (SELECT 1 FROM import_batches b WHERE b.id = r.batch_id)',
        )->execute([$this->config->previewTtlHours]);
    }

    // ------------------------------------------------------------------ staging

    /**
     * Parse the file and insert one staging row per record.
     *
     * @return array{header:list<string>,total:int}
     */
    private function stage(string $batch, string $path): array
    {
        $reader = new CsvReader($path, RowValidator::REQUIRED_COLUMNS);
        $cols = 16;
        $placeholder = '(' . implode(',', array_fill(0, $cols, '?')) . ')';
        $insertSql = 'INSERT INTO import_rows (batch_id, line, file_line, email, first_name, last_name, course_code, role, status,
                starts_at, ends_at, source_updated_at, raw, action, reason, detail) VALUES ';
        $full = $this->pdo->prepare($insertSql . implode(',', array_fill(0, self::CHUNK, $placeholder)));

        $params = [];
        $n = 0;
        $total = 0;
        $flush = function () use (&$params, &$n, $full, $insertSql, $placeholder): void {
            if ($n === 0) {
                return;
            }
            if ($n === self::CHUNK) {
                $full->execute($params);
            } else {
                $this->pdo->prepare($insertSql . implode(',', array_fill(0, $n, $placeholder)))->execute($params);
            }
            $params = [];
            $n = 0;
        };

        foreach ($reader->rows() as $item) {
            $total++;
            if ($item['record'] === null) {
                $v = new \EnrolmentSync\Validation\ValidatedRow(reason: 'missing_field', detail: (string) $item['error']);
            } else {
                $v = $this->validator->validate($item['record']);
            }
            array_push(
                $params,
                $batch,
                $item['line'],
                $item['file_line'],
                $v->email,
                $v->firstName,
                $v->lastName,
                $v->courseCode,
                $v->role,
                $v->status,
                $v->startsAt,
                $v->endsAt,
                $v->sourceUpdatedAt,
                json_encode($item['raw'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
                $v->isValid() ? null : 'skip',
                $v->reason,
                $v->detail,
            );
            if (++$n === self::CHUNK) {
                $flush();
            }
        }
        $flush();

        return ['header' => $reader->header(), 'total' => $total];
    }

    /** @return array{header:list<string>,total:int} */
    private function stageCommitted(string $batch, string $path): array
    {
        $this->pdo->beginTransaction();
        try {
            $stage = $this->stage($batch, $path);
            $this->pdo->commit();

            return $stage;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    // ------------------------------------------------------------------ classification

    /**
     * Turns every staged row that passed validation into create/update/unchanged/skip/conflict.
     * Order matters and mirrors the brief: in-file problems first, then the comparison with stored data.
     */
    private function classify(string $batch): void
    {
        $b = $this->lit($batch);
        $ts = "'YYYY-MM-DD\"T\"HH24:MI:SS\"Z\"'";

        // 1. Same person + course with different roles anywhere in the file: every such row is a conflict.
        $this->pdo->exec("
            UPDATE import_rows r
            SET action = 'conflict', reason = 'role_conflict_in_file',
                detail = 'email and course appear with different roles in this file: ' || g.roles
            FROM (SELECT email, course_code, string_agg(DISTINCT role, ', ' ORDER BY role) AS roles
                  FROM import_rows WHERE batch_id = $b AND action IS NULL
                  GROUP BY email, course_code HAVING count(DISTINCT role) > 1) g
            WHERE r.batch_id = $b AND r.action IS NULL AND r.email = g.email AND r.course_code = g.course_code");

        // 2. Repeats of the same email + course (+ role): the first occurrence wins.
        $this->pdo->exec("
            WITH ranked AS (
                SELECT line, source_updated_at,
                       row_number() OVER w AS rn,
                       first_value(line) OVER w AS first_line,
                       first_value(source_updated_at) OVER w AS first_src
                FROM import_rows WHERE batch_id = $b AND action IS NULL
                WINDOW w AS (PARTITION BY email, course_code ORDER BY line)
            )
            UPDATE import_rows r
            SET action = 'skip',
                reason = CASE WHEN k.source_updated_at < k.first_src THEN 'stale_source' ELSE 'duplicate_in_file' END,
                detail = CASE WHEN k.source_updated_at < k.first_src
                              THEN 'older source_updated_at than row ' || k.first_line || ', which wins'
                              ELSE 'same email, course and role as row ' || k.first_line || ', which wins' END
            FROM ranked k WHERE r.batch_id = $b AND r.line = k.line AND k.rn > 1");

        // 3. Never overwrite stored data with older data.
        $this->pdo->exec("
            UPDATE import_rows r
            SET action = 'skip', reason = 'stale_source',
                detail = 'stored source_updated_at ' || to_char(e.source_updated_at, $ts) || ' is newer than ' || to_char(r.source_updated_at, $ts)
            FROM people p JOIN enrolments e ON e.person_id = p.id
            WHERE r.batch_id = $b AND r.action IS NULL AND p.email = r.email
              AND e.course_code = r.course_code AND r.source_updated_at < e.source_updated_at");

        // 4. A person's display name comes from their freshest surviving row.
        $this->pdo->exec("
            UPDATE import_rows r SET name_winner = true
            FROM (SELECT DISTINCT ON (email) line FROM import_rows
                  WHERE batch_id = $b AND action IS NULL
                  ORDER BY email, source_updated_at DESC, line) w
            WHERE r.batch_id = $b AND r.line = w.line");

        // 5. What is left is compared field by field with what is stored.
        $this->pdo->exec("
            WITH c AS (
                SELECT r.line, (e.id IS NULL) AS is_new,
                       array_remove(ARRAY[
                           CASE WHEN e.id IS NOT NULL AND e.role <> r.role THEN 'role' END,
                           CASE WHEN e.id IS NOT NULL AND e.starts_at <> r.starts_at THEN 'starts_at' END,
                           CASE WHEN e.id IS NOT NULL AND e.ends_at <> r.ends_at THEN 'ends_at' END,
                           CASE WHEN e.id IS NOT NULL AND e.status <> r.status THEN 'status' END,
                           CASE WHEN e.id IS NOT NULL AND e.source_updated_at <> r.source_updated_at THEN 'source_updated_at' END,
                           CASE WHEN r.name_winner AND p.id IS NOT NULL AND r.source_updated_at >= p.names_source_updated_at
                                 AND (p.first_name <> r.first_name OR p.last_name <> r.last_name) THEN 'name' END
                       ], NULL::text) AS changes
                FROM import_rows r
                LEFT JOIN people p ON p.email = r.email
                LEFT JOIN enrolments e ON e.person_id = p.id AND e.course_code = r.course_code
                WHERE r.batch_id = $b AND r.action IS NULL
            )
            UPDATE import_rows r
            SET action = CASE WHEN c.is_new THEN 'create' WHEN cardinality(c.changes) > 0 THEN 'update' ELSE 'unchanged' END,
                reason = 'ok',
                detail = CASE WHEN c.is_new THEN 'new enrolment'
                              WHEN cardinality(c.changes) > 0 THEN 'changed: ' || array_to_string(c.changes, ', ')
                              ELSE 'no change' END
            FROM c WHERE r.batch_id = $b AND r.line = c.line");
    }

    /** @param array{header:list<string>,total:int} $stage */
    private function buildReport(string $batch, array $stage, ImportOptions $options): ImportReport
    {
        $b = $this->lit($batch);
        $byAction = [];
        $byReason = [];
        foreach ($this->pdo->query("SELECT action, reason, count(*) AS n FROM import_rows WHERE batch_id = $b GROUP BY 1, 2 ORDER BY 1, 2") as $r) {
            $byAction[$r['action']] = ($byAction[$r['action']] ?? 0) + (int) $r['n'];
            $byReason[$r['action'] . ':' . $r['reason']] = (int) $r['n'];
        }

        $existing = (int) $this->pdo->query('SELECT count(*) FROM enrolments')->fetchColumn();
        $removals = 0;
        $sample = [];
        $blocked = null;
        if ($options->prune) {
            $gone = "FROM enrolments e JOIN people p ON p.id = e.person_id
                     WHERE NOT EXISTS (SELECT 1 FROM import_rows r WHERE r.batch_id = $b AND r.email = p.email AND r.course_code = e.course_code)";
            $removals = (int) $this->pdo->query("SELECT count(*) $gone")->fetchColumn();
            $sample = $this->pdo->query("SELECT p.email, e.course_code, e.role $gone ORDER BY p.email, e.course_code LIMIT 50")->fetchAll();
            $identifiable = (int) $this->pdo->query("SELECT count(*) FROM import_rows WHERE batch_id = $b AND email IS NOT NULL AND course_code IS NOT NULL")->fetchColumn();
            if ($removals > 0 && $identifiable === 0) {
                $blocked = 'The file contains no identifiable enrolments, so applying it would delete every stored enrolment.';
            } elseif ($removals > 0 && $removals * 100 > $existing * $this->config->maxPrunePercent) {
                $blocked = sprintf(
                    'Applying this file would delete %d of %d stored enrolments (%d%%), above the %d%% safety limit.',
                    $removals,
                    $existing,
                    (int) round($removals * 100 / $existing),
                    $this->config->maxPrunePercent,
                );
            }
        }

        return new ImportReport($batch, $stage['header'], $stage['total'], $byAction, $byReason, $options->prune, $existing, $removals, $sample, $blocked);
    }

    // ------------------------------------------------------------------ apply

    /** @param array{header:list<string>,total:int} $stage */
    private function commitBatch(string $batch, array $stage, ImportOptions $options): ImportReport
    {
        $b = $this->lit($batch);
        $this->pdo->beginTransaction();
        try {
            // Imports are serialised. A second one fails fast instead of queueing behind a long run.
            $got = $this->pdo->query('SELECT pg_try_advisory_xact_lock(' . self::IMPORT_LOCK . ')')->fetchColumn();
            if ($got !== true && $got !== 't') {
                throw new BusyException('Another import is already running. Nothing was changed; try again when it has finished.');
            }

            // Classify only now, holding the lock, so decisions use the latest stored data.
            $this->classify($batch);
            $report = $this->buildReport($batch, $stage, $options);
            if ($report->pruneBlocked !== null && !$options->allowLargePrune) {
                throw new PruneBlockedException($report->pruneBlocked . ' Nothing was changed. Review the preview and confirm to proceed.');
            }

            // People first: the display name comes from the freshest row, and never from an older one.
            $this->pdo->exec("
                INSERT INTO people (email, first_name, last_name, names_source_updated_at)
                SELECT email, first_name, last_name, source_updated_at FROM import_rows
                WHERE batch_id = $b AND name_winner
                ON CONFLICT (email) DO UPDATE
                SET first_name = EXCLUDED.first_name, last_name = EXCLUDED.last_name,
                    names_source_updated_at = EXCLUDED.names_source_updated_at, updated_at = now()
                WHERE EXCLUDED.names_source_updated_at >= people.names_source_updated_at
                  AND (people.first_name, people.last_name) IS DISTINCT FROM (EXCLUDED.first_name, EXCLUDED.last_name)");

            $this->pdo->exec("
                INSERT INTO enrolments (person_id, course_code, role, starts_at, ends_at, status, source_updated_at)
                SELECT p.id, r.course_code, r.role, r.starts_at, r.ends_at, r.status, r.source_updated_at
                FROM import_rows r JOIN people p ON p.email = r.email
                WHERE r.batch_id = $b AND r.action IN ('create', 'update')
                ON CONFLICT (person_id, course_code) DO UPDATE
                SET role = EXCLUDED.role, starts_at = EXCLUDED.starts_at, ends_at = EXCLUDED.ends_at,
                    status = EXCLUDED.status, source_updated_at = EXCLUDED.source_updated_at, updated_at = now()
                WHERE enrolments.source_updated_at <= EXCLUDED.source_updated_at");

            $removed = 0;
            $peopleRemoved = 0;
            if ($options->prune) {
                $removed = (int) $this->pdo->exec("
                    DELETE FROM enrolments e USING people p
                    WHERE p.id = e.person_id
                      AND NOT EXISTS (SELECT 1 FROM import_rows r WHERE r.batch_id = $b AND r.email = p.email AND r.course_code = e.course_code)");
                $peopleRemoved = (int) $this->pdo->exec(
                    'DELETE FROM people p WHERE NOT EXISTS (SELECT 1 FROM enrolments e WHERE e.person_id = p.id)',
                );
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $report->removed = $removed;
        $report->peopleRemoved = $peopleRemoved;
        $report->applied = true;

        return $report;
    }

    // ------------------------------------------------------------------ helpers

    /** @return \Generator<int,array<string,mixed>> */
    public function iterateRows(string $batch): \Generator
    {
        $after = 0;
        $stmt = $this->pdo->prepare(
            'SELECT line, file_line, action, reason, detail, raw FROM import_rows WHERE batch_id = ? AND line > ? ORDER BY line LIMIT ' . self::PAGE,
        );
        while (true) {
            $stmt->execute([$batch, $after]);
            $rows = $stmt->fetchAll();
            if ($rows === []) {
                return;
            }
            foreach ($rows as $r) {
                $after = (int) $r['line'];
                $r['line'] = (int) $r['line'];
                $r['file_line'] = (int) $r['file_line'];
                $r['raw'] = json_decode((string) $r['raw'], true);
                yield $r;
            }
        }
    }

    /**
     * @param array{action?:string,reason?:string,q?:string} $filters
     * @return array{string,list<string>}
     */
    private function filterSql(string $id, array $filters): array
    {
        $where = ['batch_id = ?'];
        $params = [$id];
        if (!empty($filters['action'])) {
            $where[] = 'action = ?';
            $params[] = $filters['action'];
        }
        if (!empty($filters['reason'])) {
            $where[] = 'reason = ?';
            $params[] = $filters['reason'];
        }
        if (!empty($filters['q'])) {
            $where[] = "(email ILIKE ? OR course_code ILIKE ? OR raw::text ILIKE ?)";
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $filters['q']) . '%';
            array_push($params, $like, $like, $like);
        }

        return [implode(' AND ', $where), $params];
    }

    /** @return array<string,mixed> */
    private function batch(string $id): array
    {
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id)) {
            throw new NotFoundException('Unknown preview.');
        }
        $stmt = $this->pdo->prepare('SELECT * FROM import_batches WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new NotFoundException('Unknown or expired preview.');
        }

        return $row;
    }

    private function deleteBatchRows(string $batch): void
    {
        try {
            $this->pdo->prepare('DELETE FROM import_rows WHERE batch_id = ?')->execute([$batch]);
        } catch (PDOException) {
            // Best effort: scratch rows are harmless and are purged with expired previews.
        }
    }

    /** Batch ids are generated here or validated by batch(); quoting is belt and braces. */
    private function lit(string $uuid): string
    {
        if (!preg_match('/^[0-9a-f-]{36}$/', $uuid)) {
            throw new \InvalidArgumentException('Bad batch id');
        }

        return "'" . $uuid . "'::uuid";
    }

    private static function uuid(): string
    {
        $d = random_bytes(16);
        $d[6] = chr((ord($d[6]) & 0x0f) | 0x40);
        $d[8] = chr((ord($d[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
    }

    /**
     * @template T
     * @param callable():T $fn
     * @return T
     */
    private function guard(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (PDOException $e) {
            throw new DatabaseException('Database error: ' . Database::cleanMessage($e), 0, $e);
        }
    }
}
