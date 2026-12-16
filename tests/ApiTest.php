<?php

declare(strict_types=1);

namespace Tests;

/** Starts PHP's built-in server and drives the API with curl, the way the web UI does. */
final class ApiServer
{
    public static ?array $proc = null;
    public static int $port = 0;

    public static function start(): void
    {
        if (self::$proc !== null) {
            return;
        }
        if (!trim((string) shell_exec('command -v curl'))) {
            throw new SkipTest('curl not installed');
        }
        emptyDb();
        self::$port = random_int(20000, 40000);
        $env = ['DB_NAME' => testConfig()->dbName, 'SYNC_STORAGE_DIR' => sys_get_temp_dir() . '/sync_api_' . self::$port] + getenv();
        $proc = proc_open(
            [PHP_BINARY, '-d', 'upload_max_filesize=64M', '-d', 'post_max_size=64M', '-S', '127.0.0.1:' . self::$port, '-t', __DIR__ . '/../public', __DIR__ . '/../public/index.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            $env,
        );
        self::$proc = [$proc];
        register_shutdown_function(static fn() => proc_terminate($proc));
        for ($i = 0; $i < 50; $i++) {
            if (@file_get_contents('http://127.0.0.1:' . self::$port . '/api/health')) {
                return;
            }
            usleep(100000);
        }
        throw new \RuntimeException('API server did not start');
    }

    /** @return array{int,string} */
    public static function curl(array $args): array
    {
        $cmd = 'curl -s -o /dev/stdout -w "\n%{http_code}" ' . implode(' ', array_map('escapeshellarg', $args));
        $out = (string) shell_exec($cmd);
        $pos = strrpos($out, "\n");

        return [(int) substr($out, $pos + 1), substr($out, 0, $pos)];
    }
}

test('api: upload -> preview -> filtered rows -> apply -> rejects.csv', function () {
    ApiServer::start();
    $base = 'http://127.0.0.1:' . ApiServer::$port;

    [$status, $body] = ApiServer::curl(['-F', 'file=@' . SAMPLE, $base . '/api/previews']);
    assertSame(201, $status, $body);
    $preview = json_decode($body, true);
    assertSame(36, $preview['total_rows']);
    assertSame(32, $preview['actions']['create']);
    assertSame(0, count_rows(db(), 'enrolments'), 'previewing writes nothing');

    [$status, $body] = ApiServer::curl([$base . '/api/previews/' . $preview['id'] . '/rows?action=conflict']);
    $rows = json_decode($body, true);
    assertSame(200, $status);
    assertSame(2, $rows['total']);
    assertSame('role_conflict_in_file', $rows['rows'][0]['reason']);

    [, $body] = ApiServer::curl([$base . '/api/previews/' . $preview['id'] . '/rows?q=USER10@&per_page=5']);
    assertSame(1, json_decode($body, true)['total'], 'search matches the original values too');

    [$status, $body] = ApiServer::curl([$base . '/api/previews/' . $preview['id'] . '/rejects.csv']);
    assertSame(200, $status);
    assertSame(5, count(array_filter(explode("\n", trim($body)))), 'header + 4 rejected rows');

    [$status, $body] = ApiServer::curl(['-X', 'POST', $base . '/api/previews/' . $preview['id'] . '/apply']);
    assertSame(200, $status, $body);
    $result = json_decode($body, true);
    assertSame(true, $result['applied']);
    assertSame(32, count_rows(db(), 'enrolments'));

    // Applying the same preview again is harmless.
    [, $body] = ApiServer::curl(['-X', 'POST', $base . '/api/previews/' . $preview['id'] . '/apply']);
    assertSame(32, json_decode($body, true)['actions']['unchanged']);
});

test('api: errors are JSON with sensible status codes', function () {
    ApiServer::start();
    $base = 'http://127.0.0.1:' . ApiServer::$port;
    [$status, $body] = ApiServer::curl(['-X', 'POST', $base . '/api/previews']);
    assertSame(400, $status);
    assertSame('usage', json_decode($body, true)['error']['code']);

    [$status] = ApiServer::curl([$base . '/api/previews/not-a-real-id']);
    assertSame(404, $status);

    $bad = tempFile("a,b\n1,2\n");
    [$status, $body] = ApiServer::curl(['-F', 'file=@' . $bad, $base . '/api/previews']);
    assertSame(422, $status);
    assertContains('missing required column', json_decode($body, true)['error']['message']);
});
