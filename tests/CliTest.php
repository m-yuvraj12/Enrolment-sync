<?php

declare(strict_types=1);

namespace Tests;

use EnrolmentSync\Cli\Application;

/** @return array{int,string,string} exit code, stdout, stderr */
function cli(array $args): array
{
    $out = fopen('php://memory', 'w+');
    $err = fopen('php://memory', 'w+');
    $code = (new Application(testConfig(), $out, $err))->run($args);
    rewind($out);
    rewind($err);

    return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
}

test('cli: --dry-run --format=json prints exactly the documented shape and nothing else', function () {
    emptyDb();
    [$code, $out, $err] = cli(['import', '--file', SAMPLE, '--dry-run', '--format=json']);
    assertSame(0, $code);
    assertSame('', $err);
    assertTrue(str_starts_with($out, '{"rows":[{"line":1,"action":"create","reason":"ok"},{"line":2,'), 'compact JSON, no extra whitespace');
    $json = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
    assertSame(['rows'], array_keys($json));
    assertSame(36, count($json['rows']));
    foreach ($json['rows'] as $row) {
        assertSame(['line', 'action', 'reason'], array_keys($row));
    }
    assertSame(['line' => 5, 'action' => 'skip', 'reason' => 'invalid_email'], $json['rows'][4]);
    assertSame(['line' => 15, 'action' => 'conflict', 'reason' => 'role_conflict_in_file'], $json['rows'][14]);
});

test('cli: an empty result still produces valid JSON', function () {
    emptyDb();
    [$code, $out] = cli(['import', '--file', tempFile(HEADER . "\n"), '--dry-run', '--format=json']);
    assertSame(0, $code);
    assertSame('{"rows":[]}', trim($out));
});

test('cli: a dry run does not modify existing data', function () {
    $pdo = emptyDb();
    service($pdo)->apply(tempFile(csv([row(), row(['email' => 'b@example.com'])])), new \EnrolmentSync\Import\ImportOptions());
    $snapshot = $pdo->query('SELECT * FROM enrolments ORDER BY id')->fetchAll();
    $people = $pdo->query('SELECT * FROM people ORDER BY id')->fetchAll();

    [$code, $out] = cli(['import', '--file', tempFile(csv([row(['status' => 'suspended', 'source_updated_at' => '2026-05-01T00:00:00'])])), '--dry-run']);
    assertSame(0, $code);
    assertContains('update', $out);
    assertContains('that would be deleted', $out);
    assertSame($snapshot, $pdo->query('SELECT * FROM enrolments ORDER BY id')->fetchAll());
    assertSame($people, $pdo->query('SELECT * FROM people ORDER BY id')->fetchAll());
    assertSame(0, count_rows($pdo, 'import_rows'));
});

test('cli: bad invocations exit 2 with a message on stderr and nothing on stdout', function () {
    emptyDb();
    foreach ([[], ['import'], ['import', '--file'], ['import', '--file', 'x', '--format=xml'], ['import', '--file', 'x', '--nope'], ['nonsense']] as $args) {
        [$code, $out, $err] = cli($args);
        assertSame(2, $code, json_encode($args));
        assertSame('', $out);
        assertContains('Usage', $err);
    }
});

test('cli: unreadable or malformed files exit 1 with a clear message and, in json mode, no partial stdout', function () {
    emptyDb();
    [$code, $out, $err] = cli(['import', '--file', '/definitely/not/here.csv', '--format=json']);
    assertSame(1, $code);
    assertSame('', $out);
    assertContains('Cannot read file', $err);

    [$code, $out, $err] = cli(['import', '--file', tempFile("a,b\n1,2\n"), '--format=json']);
    assertSame(1, $code);
    assertSame('', $out);
    assertContains('missing required column', $err);
});

test('cli: a short row in the middle of a file is reported, the rest is imported', function () {
    $pdo = emptyDb();
    $file = tempFile(HEADER . "\r\n" . row() . "\r\nb@example.com,Bob\r\n" . row(['email' => 'c@example.com']) . "\r\n");
    [$code, $out] = cli(['import', '--file', $file, '--format=json']);
    assertSame(0, $code);
    assertSame([['line' => 1, 'action' => 'create', 'reason' => 'ok'], ['line' => 2, 'action' => 'skip', 'reason' => 'missing_field'], ['line' => 3, 'action' => 'create', 'reason' => 'ok']], json_decode($out, true)['rows']);
    assertSame(2, count_rows($pdo, 'enrolments'));
});

test('cli: --rejects writes the rows that need fixing with their original values and the reason', function () {
    emptyDb();
    $rej = sys_get_temp_dir() . '/rejects_' . bin2hex(random_bytes(4)) . '.csv';
    [$code] = cli(['import', '--file', tempFile(csv([row(), row(['email' => 'bad']), row(['email' => 'c@example.com', 'last_name' => ''])])), '--dry-run', '--rejects=' . $rej]);
    assertSame(0, $code);
    $lines = array_map('str_getcsv', file($rej, FILE_IGNORE_NEW_LINES));
    assertSame(3, count($lines), 'header plus two rejects');
    assertSame(['line', 'file_line', 'action', 'reason', 'detail'], array_slice($lines[0], 0, 5));
    assertSame('invalid_email', $lines[1][3]);
    assertSame('bad', $lines[1][5], 'original email value preserved so it can be fixed and re-uploaded');
    assertSame('missing_field', $lines[2][3]);
    unlink($rej);
});

test('cli: database down is a clean error, not a stack trace', function () {
    $cfg = testConfig();
    $err = fopen('php://memory', 'w+');
    $bad = new \EnrolmentSync\Config('localhost', 1, 'x', 'x', 'x');
    $code = (new Application($bad, fopen('php://memory', 'w+'), $err))->run(['import', '--file', SAMPLE, '--dry-run']);
    rewind($err);
    assertSame(1, $code);
    assertContains('Cannot connect to PostgreSQL', (string) stream_get_contents($err));
});
