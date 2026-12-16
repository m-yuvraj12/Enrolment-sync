<?php

declare(strict_types=1);

namespace Tests;

use EnrolmentSync\Mcp\McpServer;

function mcpCall(McpServer $s, string $tool, array $args): array
{
    $r = $s->handleMessage(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args]]));

    return ['error' => $r['result']['isError'], 'data' => json_decode($r['result']['content'][0]['text'], true)];
}

test('mcp: exposes exactly preview_import and apply_import', function () {
    $s = new McpServer(testConfig());
    $init = $s->handleMessage('{"jsonrpc":"2.0","id":1,"method":"initialize","params":{}}');
    assertSame('enrolment-sync', $init['result']['serverInfo']['name']);
    assertSame(null, $s->handleMessage('{"jsonrpc":"2.0","method":"notifications/initialized"}'), 'notifications get no reply');
    $tools = $s->handleMessage('{"jsonrpc":"2.0","id":2,"method":"tools/list"}')['result']['tools'];
    assertSame(['preview_import', 'apply_import'], array_column($tools, 'name'));
});

test('mcp: apply_import refuses without a token, with a made-up token, and for a file that changed after preview', function () {
    $pdo = emptyDb();
    $s = new McpServer(testConfig());
    $file = tempFile(csv([row()]));

    $r = mcpCall($s, 'apply_import', ['file' => $file, 'token' => '']);
    assertTrue($r['error']);
    assertSame('preview_required', $r['data']['error']);
    $r = mcpCall($s, 'apply_import', ['file' => $file, 'token' => 'deadbeef']);
    assertSame('preview_required', $r['data']['error']);
    assertSame(0, (int) $pdo->query("SELECT count(*) FROM information_schema.tables WHERE table_schema='public'")->fetchColumn(), 'nothing touched');

    $preview = mcpCall($s, 'preview_import', ['file' => $file]);
    assertTrue(!$preview['error']);
    assertSame(1, $preview['data']['summary']['actions']['create']);
    assertSame(0, (int) $pdo->query("SELECT count(*) FROM information_schema.tables WHERE table_schema='public'")->fetchColumn(), 'preview writes nothing');

    file_put_contents($file, csv([row(['email' => 'other@example.com'])]));
    $r = mcpCall($s, 'apply_import', ['file' => $file, 'token' => $preview['data']['token']]);
    assertSame('token_mismatch', $r['data']['error']);
});

test('mcp: a previewed file applies once; the token cannot be replayed', function () {
    $pdo = emptyDb();
    $s = new McpServer(testConfig());
    $file = tempFile(csv([row(), row(['email' => 'bad'])]));
    $preview = mcpCall($s, 'preview_import', ['file' => $file]);
    assertSame(1, count($preview['data']['problem_rows']));
    assertSame('invalid_email', $preview['data']['problem_rows'][0]['reason']);

    $r = mcpCall($s, 'apply_import', ['file' => $file, 'token' => $preview['data']['token']]);
    assertTrue(!$r['error']);
    assertSame(1, count_rows($pdo, 'enrolments'));

    $again = mcpCall($s, 'apply_import', ['file' => $file, 'token' => $preview['data']['token']]);
    assertTrue($again['error']);
    assertSame('preview_required', $again['data']['error']);
});

test('mcp: bad arguments are tool errors, not crashes', function () {
    $s = new McpServer(testConfig());
    $r = mcpCall($s, 'preview_import', ['file' => '/no/such.csv']);
    assertTrue($r['error']);
    assertSame('invalid_arguments', $r['data']['error']);
    $r = mcpCall($s, 'preview_import', []);
    assertSame('invalid_arguments', $r['data']['error']);
});
