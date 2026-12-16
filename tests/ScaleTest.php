<?php

declare(strict_types=1);

namespace Tests;

/** Set SYNC_SKIP_SLOW=1 to skip. Proves the 200,000 row / memory_limit=128M requirement end to end. */
test('scale: 200,000 messy rows import under memory_limit=128M, and importing again changes nothing', function () {
    if (getenv('SYNC_SKIP_SLOW')) {
        throw new SkipTest('SYNC_SKIP_SLOW set');
    }
    $pdo = emptyDb();
    \EnrolmentSync\Schema::ensure($pdo);
    $path = sys_get_temp_dir() . '/scale_' . bin2hex(random_bytes(4)) . '.csv';
    $f = fopen($path, 'wb');
    fwrite($f, HEADER . ",notes\r\n");
    $good = 0;
    for ($i = 1; $i <= 200000; $i++) {
        $email = "user$i@Example.com";
        $start = '2026-03-11T09:00:00';
        if ($i % 50 === 0) {
            $email = "broken$i";          // invalid_email
        } elseif ($i % 70 === 0) {
            $start = '2026-02-30T09:00:00'; // bad_date
        } else {
            $good++;
        }
        fwrite($f, implode(',', [$email, "FIRST$i", "last$i", 'C' . ($i % 40), 'student', $start, '2026-11-11T17:00:00', 'active', '2026-02-11T08:00:00', '']) . "\r\n");
    }
    fclose($f);

    $env = ['DB_NAME' => testConfig()->dbName] + getenv();
    $run = function (array $args) use ($env): array {
        $p = proc_open([PHP_BINARY, '-d', 'memory_limit=128M', __DIR__ . '/../bin/sync', 'import', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);

        return [proc_close($p), $out, $err];
    };

    [$code, $out, $err] = $run(['--file', $path, '--dry-run', '--format=json']);
    assertSame(0, $code, "dry run: $err");
    assertSame(200000, substr_count($out, '"line"'));
    assertSame(0, count_rows($pdo, 'enrolments'));

    [$code, , $err] = $run(['--file', $path]);
    assertSame(0, $code, "apply: $err");
    assertSame($good, count_rows($pdo, 'enrolments'));

    [$code, $out, $err] = $run(['--file', $path, '--format=json']);
    assertSame(0, $code, "second apply: $err");
    assertSame($good, substr_count($out, '"action":"unchanged"'), 'second import changes nothing');
    assertSame(0, substr_count($out, '"action":"update"') + substr_count($out, '"action":"create"'));
    unlink($path);
});
