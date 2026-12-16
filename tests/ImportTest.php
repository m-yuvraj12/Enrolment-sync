<?php

declare(strict_types=1);

namespace Tests;

use EnrolmentSync\Import\ImportOptions;

const SAMPLE = __DIR__ . '/../sample/enrolments_sample.csv';

test('dry run on a completely empty database: classifies the sample file and leaves no trace', function () {
    $pdo = emptyDb();
    $rows = [];
    $report = service($pdo)->dryRun(SAMPLE, new ImportOptions(), function (array $r) use (&$rows): void {
        $rows[$r['line']] = $r['action'] . ':' . $r['reason'];
    });

    assertSame(36, $report->totalRows);
    assertSame('skip:invalid_email', $rows[5], 'john@example.com@example.com');
    assertSame('skip:missing_field', $rows[10], 'empty last_name');
    assertSame('conflict:role_conflict_in_file', $rows[15], 'user15 as assistant');
    assertSame('conflict:role_conflict_in_file', $rows[16], 'USER15 as teacher: same person after normalising');
    assertSame('create:ok', $rows[1]);
    assertSame(32, $report->count('create'));
    assertSame(2, $report->count('conflict'));
    assertSame(2, $report->count('skip'));
    $tables = (int) $pdo->query("SELECT count(*) FROM information_schema.tables WHERE table_schema = 'public'")->fetchColumn();
    assertSame(0, $tables, 'a dry run must not even leave tables behind');
});

test('apply writes the file; applying the same file again changes nothing', function () {
    $pdo = emptyDb();
    $svc = service($pdo);
    $csv = csv([row(), row(['email' => 'b@example.com', 'course_code' => 'BIO150'])]);
    [$first] = apply($svc, $csv);
    assertSame(2, $first->count('create'));
    assertSame(2, count_rows($pdo, 'enrolments'));
    $before = $pdo->query('SELECT id, updated_at FROM enrolments ORDER BY id')->fetchAll();

    [$second, $rows] = apply($svc, $csv);
    assertSame(2, $second->count('unchanged'));
    assertSame(0, $second->count('create') + $second->count('update'));
    assertSame(['unchanged:ok', 'unchanged:ok'], array_values($rows));
    assertSame($before, $pdo->query('SELECT id, updated_at FROM enrolments ORDER BY id')->fetchAll(), 'rows must be untouched, even updated_at');
    assertSame(0, count_rows($pdo, 'import_rows'), 'staging rows are cleaned up');
});

test('timestamps are stored in UTC, emails and names normalised', function () {
    $pdo = emptyDb();
    apply(service($pdo), csv([row(['email' => ' Ann.LEE@Example.COM ', 'first_name' => 'ANN', 'last_name' => "o'brien"])]));
    $r = $pdo->query("SELECT p.email, p.first_name, p.last_name,
            to_char(e.starts_at, 'YYYY-MM-DD HH24:MI') s, to_char(e.ends_at, 'YYYY-MM-DD HH24:MI') e, to_char(e.source_updated_at, 'YYYY-MM-DD HH24:MI') u
            FROM enrolments e JOIN people p ON p.id = e.person_id")->fetch();
    assertSame('ann.lee@example.com', $r['email']);
    assertSame('Ann', $r['first_name']);
    assertSame("O'Brien", $r['last_name']);
    assertSame('2026-02-28 20:00', $r['s'], '2026-03-01 09:00 NZDT (+13)');
    assertSame('2026-11-01 04:00', $r['e'], '2026-11-01 17:00 NZDT (+13)');
    assertSame('2026-01-31 19:00', $r['u']);
});

test('stale data never overwrites newer stored data; newer data does', function () {
    $pdo = emptyDb();
    $svc = service($pdo);
    apply($svc, csv([row(['status' => 'active', 'source_updated_at' => '2026-02-10T08:00:00'])]));

    [$rep, $rows] = apply($svc, csv([row(['status' => 'suspended', 'source_updated_at' => '2026-02-01T08:00:00'])]));
    assertSame(['skip:stale_source'], array_values($rows));
    assertSame('active', $pdo->query('SELECT status FROM enrolments')->fetchColumn(), 'stored value kept');

    [$rep, $rows] = apply($svc, csv([row(['status' => 'suspended', 'source_updated_at' => '2026-02-20T08:00:00'])]));
    assertSame(['update:ok'], array_values($rows));
    assertSame('suspended', $pdo->query('SELECT status FROM enrolments')->fetchColumn());
});

test('stale file with prune on: the skipped row still protects its enrolment from deletion', function () {
    $pdo = emptyDb();
    $svc = service($pdo);
    apply($svc, csv([row(['source_updated_at' => '2026-02-10T08:00:00'])]));
    [$rep] = apply($svc, csv([row(['source_updated_at' => '2026-02-01T08:00:00'])]));
    assertSame(0, $rep->removed);
    assertSame(1, count_rows($pdo, 'enrolments'));
});

test('in-file rules: duplicate, stale duplicate, and role conflicts (invalid rows take no part)', function () {
    $pdo = emptyDb();
    [$rep, $rows] = dry(service($pdo), csv([
        row(['source_updated_at' => '2026-02-05T08:00:00']),                                   // 1 first wins
        row(['source_updated_at' => '2026-02-05T08:00:00', 'first_name' => 'Other']),          // 2 duplicate_in_file
        row(['source_updated_at' => '2026-02-01T08:00:00']),                                   // 3 stale_source (older than row 1)
        row(['source_updated_at' => '2026-03-01T08:00:00']),                                   // 4 newer, but first occurrence still wins
        row(['email' => 'c@example.com', 'role' => 'student']),                                // 5 conflict
        row(['email' => 'c@example.com', 'role' => 'teacher']),                                // 6 conflict
        row(['email' => 'c@example.com', 'role' => 'student', 'status' => 'suspended']),       // 7 conflict (every row of the pair)
        row(['email' => 'd@example.com', 'role' => 'student']),                                // 8 create: row 9 is invalid, so no conflict
        row(['email' => 'd@example.com', 'role' => 'teacher', 'starts_at' => '2026-13-45T00:00:00']), // 9 bad_date
    ]));
    assertSame([
        1 => 'create:ok', 2 => 'skip:duplicate_in_file', 3 => 'skip:stale_source', 4 => 'skip:duplicate_in_file',
        5 => 'conflict:role_conflict_in_file', 6 => 'conflict:role_conflict_in_file', 7 => 'conflict:role_conflict_in_file',
        8 => 'create:ok', 9 => 'skip:bad_date',
    ], $rows);
});

test('validation failures use the right reason code and end up skipped', function () {
    [$rep, $rows] = dry(service(emptyDb()), csv([
        row(['email' => 'nope']),
        row(['first_name' => '']),
        row(['starts_at' => 'soon']),
        row(['starts_at' => '2026-05-01T09:00:00', 'ends_at' => '2026-04-01T09:00:00']),
    ]));
    assertSame([1 => 'skip:invalid_email', 2 => 'skip:missing_field', 3 => 'skip:bad_date', 4 => 'skip:ends_before_start'], $rows);
});

test('file is the source of truth: enrolments missing from the file are removed, with their orphaned people', function () {
    $pdo = emptyDb();
    $svc = service($pdo);
    $keep = row(['email' => 'keep@example.com']);
    $drop = row(['email' => 'drop@example.com']);
    $broken = row(['email' => 'broken@example.com', 'starts_at' => 'bad']);
    apply($svc, csv([$keep, $drop, row(['email' => 'broken@example.com'])]));
    assertSame(3, count_rows($pdo, 'enrolments'));

    [$preview] = dry($svc, csv([$keep, $broken]));
    assertSame(1, $preview->removals, 'preview reports what would be removed');
    assertSame('drop@example.com', $preview->removalSample[0]['email']);
    assertSame(3, count_rows($pdo, 'enrolments'), 'dry run deletes nothing');

    [$rep] = apply($svc, csv([$keep, $broken]), new ImportOptions(allowLargePrune: true));
    assertSame(1, $rep->removed);
    $left = $pdo->query('SELECT p.email FROM enrolments e JOIN people p ON p.id = e.person_id ORDER BY 1')->fetchAll(\PDO::FETCH_COLUMN);
    assertSame(['broken@example.com', 'keep@example.com'], $left, 'a row with a bad date must not delete the enrolment it refers to');
    assertSame(2, count_rows($pdo, 'people'));
});

test('prune can be switched off', function () {
    $pdo = emptyDb();
    $svc = service($pdo);
    apply($svc, csv([row(['email' => 'a@example.com']), row(['email' => 'b@example.com'])]));
    [$rep] = apply($svc, csv([row(['email' => 'a@example.com'])]), new ImportOptions(prune: false));
    assertSame(0, $rep->removals);
    assertSame(2, count_rows($pdo, 'enrolments'));
});

test('safety limit: a file that would delete most of the database is refused unless confirmed', function () {
    $pdo = emptyDb();
    $svc = service($pdo);
    $all = [];
    for ($i = 1; $i <= 10; $i++) {
        $all[] = row(['email' => "u$i@example.com"]);
    }
    apply($svc, csv($all));

    [$preview] = dry($svc, csv([$all[0]]));
    assertTrue($preview->pruneBlocked !== null, 'preview warns');
    assertThrows(\EnrolmentSync\Exception\PruneBlockedException::class, fn() => apply($svc, csv([$all[0]])));
    assertSame(10, count_rows($pdo, 'enrolments'), 'nothing was changed');

    // An entirely unusable file must not wipe the database either.
    assertThrows(\EnrolmentSync\Exception\PruneBlockedException::class, fn() => apply($svc, csv([row(['email' => 'broken'])]), new ImportOptions()));

    [$rep] = apply($svc, csv([$all[0]]), new ImportOptions(allowLargePrune: true));
    assertSame(9, $rep->removed);
});

test('names: freshest row wins and older names never overwrite newer ones', function () {
    $pdo = emptyDb();
    $svc = service($pdo);
    apply($svc, csv([
        row(['course_code' => 'A1', 'first_name' => 'Old', 'source_updated_at' => '2026-01-01T00:00:00']),
        row(['course_code' => 'B2', 'first_name' => 'Newer', 'source_updated_at' => '2026-02-01T00:00:00']),
    ]));
    assertSame('Newer', $pdo->query('SELECT first_name FROM people')->fetchColumn());

    // An older file arrives later: the enrolment is unchanged and the name must not regress.
    [$rep, $rows] = apply($svc, csv([
        row(['course_code' => 'A1', 'first_name' => 'Ancient', 'source_updated_at' => '2026-01-01T00:00:00']),
        row(['course_code' => 'B2', 'first_name' => 'Newer', 'source_updated_at' => '2026-02-01T00:00:00']),
    ]));
    assertSame('Newer', $pdo->query('SELECT first_name FROM people')->fetchColumn());

    // A genuinely newer name is an update, reported as such.
    [$rep, $rows] = apply($svc, csv([
        row(['course_code' => 'A1', 'first_name' => 'Latest', 'source_updated_at' => '2026-03-01T00:00:00']),
        row(['course_code' => 'B2', 'first_name' => 'Newer', 'source_updated_at' => '2026-02-01T00:00:00']),
    ]));
    assertSame('Latest', $pdo->query('SELECT first_name FROM people')->fetchColumn());
    assertSame('update:ok', $rows[1]);
    assertSame('unchanged:ok', $rows[2]);
});

test('a role change for the same person and course in a later file is an update, not a second enrolment', function () {
    $pdo = emptyDb();
    $svc = service($pdo);
    apply($svc, csv([row(['role' => 'student'])]));
    [$rep, $rows] = apply($svc, csv([row(['role' => 'teacher', 'source_updated_at' => '2026-03-01T08:00:00'])]));
    assertSame(['update:ok'], array_values($rows));
    assertSame(1, count_rows($pdo, 'enrolments'));
    assertSame('teacher', $pdo->query('SELECT role FROM enrolments')->fetchColumn());
});

test('concurrent imports: while one holds the import lock a second is refused cleanly and changes nothing', function () {
    $pdo = emptyDb();
    $svc = service($pdo);
    apply($svc, csv([row()]));
    $other = db();
    $other->beginTransaction();
    $other->exec('SELECT pg_advisory_xact_lock(7243002)'); // what a running import holds

    $e = assertThrows(\EnrolmentSync\Exception\BusyException::class, fn() => apply($svc, csv([row(['email' => 'new@example.com'])]), new ImportOptions(prune: false)));
    assertContains('Another import', $e->getMessage());
    $other->rollBack();
    assertSame(1, count_rows($pdo, 'people'));
    apply($svc, csv([row(['email' => 'new@example.com'])]), new ImportOptions(prune: false));
    assertSame(2, count_rows($pdo, 'people'), 'works once the lock is free');
});

test('concurrent imports: parallel CLI processes never corrupt data', function () {
    $pdo = emptyDb();
    $lines = [];
    for ($i = 1; $i <= 6000; $i++) {
        $lines[] = row(['email' => "p$i@example.com", 'course_code' => 'C' . ($i % 7)]);
    }
    $file = tempFile(csv($lines));
    $env = ['DB_NAME' => testConfig()->dbName] + getenv();
    $procs = [];
    for ($i = 0; $i < 4; $i++) {
        $procs[] = proc_open([PHP_BINARY, __DIR__ . '/../bin/sync', 'import', '--file', $file, '--format=json'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i], null, $env);
    }
    $codes = [];
    foreach ($procs as $i => $p) {
        stream_get_contents($pipes[$i][1]);
        stream_get_contents($pipes[$i][2]);
        $codes[] = proc_close($p);
    }
    assertTrue(in_array(0, $codes, true), 'at least one import completes: ' . json_encode($codes));
    assertTrue(array_diff($codes, [0, 3]) === [], 'others either finish or report "busy" (exit 3): ' . json_encode($codes));
    assertSame(6000, count_rows($pdo, 'enrolments'));
    assertSame(6000, count_rows($pdo, 'people'));
    $dupes = (int) $pdo->query('SELECT count(*) FROM (SELECT person_id, course_code FROM enrolments GROUP BY 1, 2 HAVING count(*) > 1) d')->fetchColumn();
    assertSame(0, $dupes);
});
