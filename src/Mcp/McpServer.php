<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

use EnrolmentSync\Config;
use EnrolmentSync\Database;
use EnrolmentSync\Exception\SyncException;
use EnrolmentSync\Import\ImportOptions;
use EnrolmentSync\Import\ImportReport;
use EnrolmentSync\Import\ImportService;

/**
 * MCP server over stdio (newline-delimited JSON-RPC 2.0) exposing the import core as two tools.
 *
 * apply_import refuses to run unless preview_import issued a token for the *same file content*.
 * A token is single use, expires after an hour and dies with the process, so an agent cannot apply
 * a file nobody looked at, or a file that changed after it was previewed.
 */
final class McpServer
{
    private const PROTOCOL = '2024-11-05';
    private const TOKEN_TTL = 3600;
    private const SAMPLE_ROWS = 50;

    /** @var array<string,array{sha:string,prune:bool,expires:int}> */
    private array $tokens = [];

    public function __construct(private readonly Config $config)
    {
    }

    /** @param resource $in @param resource $out */
    public function run($in, $out): void
    {
        while (($line = fgets($in)) !== false) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $response = $this->handleMessage($line);
            if ($response !== null) {
                fwrite($out, json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
            }
        }
    }

    /** @return array<string,mixed>|null */
    public function handleMessage(string $json): ?array
    {
        $msg = json_decode($json, true);
        if (!is_array($msg) || ($msg['jsonrpc'] ?? '') !== '2.0') {
            return ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32700, 'message' => 'Invalid JSON-RPC message']];
        }
        $id = $msg['id'] ?? null;
        $method = (string) ($msg['method'] ?? '');
        $isNotification = !array_key_exists('id', $msg);

        try {
            $result = match ($method) {
                'initialize' => [
                    'protocolVersion' => self::PROTOCOL,
                    'capabilities' => ['tools' => new \stdClass()],
                    'serverInfo' => ['name' => 'enrolment-sync', 'version' => '1.0.0'],
                ],
                'ping' => new \stdClass(),
                'tools/list' => ['tools' => $this->tools()],
                'tools/call' => $this->callTool((string) ($msg['params']['name'] ?? ''), (array) ($msg['params']['arguments'] ?? [])),
                default => $isNotification ? null : throw new \InvalidArgumentException('Method not found: ' . $method, -32601),
            };
        } catch (\InvalidArgumentException $e) {
            return $isNotification ? null : ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $e->getCode() ?: -32602, 'message' => $e->getMessage()]];
        }

        return $isNotification ? null : ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** @return list<array<string,mixed>> */
    private function tools(): array
    {
        $file = ['type' => 'string', 'description' => 'Absolute path to the CSV file on the machine running this server.'];

        return [
            [
                'name' => 'preview_import',
                'description' => 'Dry-run an enrolment CSV against the database. Writes nothing. Returns counts per action/reason, '
                    . 'the rows that are skipped or in conflict, enrolments that would be deleted, and a one-time token '
                    . 'that apply_import requires. Review the result before applying.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'file' => $file,
                    'prune' => ['type' => 'boolean', 'description' => 'Delete enrolments missing from the file (default true).'],
                ], 'required' => ['file']],
            ],
            [
                'name' => 'apply_import',
                'description' => 'Apply a previewed file to the database. Requires the token returned by preview_import for the same, unchanged file.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'file' => $file,
                    'token' => ['type' => 'string', 'description' => 'Token from preview_import.'],
                    'allow_large_prune' => ['type' => 'boolean', 'description' => 'Confirm a deletion above the safety limit.'],
                ], 'required' => ['file', 'token']],
            ],
        ];
    }

    /** @param array<string,mixed> $args @return array<string,mixed> */
    private function callTool(string $name, array $args): array
    {
        try {
            return match ($name) {
                'preview_import' => $this->preview($args),
                'apply_import' => $this->apply($args),
                default => throw new \InvalidArgumentException('Unknown tool: ' . $name, -32602),
            };
        } catch (SyncException $e) {
            return $this->toolResult(['error' => $e->errorCode, 'message' => $e->getMessage()], true);
        } catch (\InvalidArgumentException $e) {
            if ($e->getCode() === -32602) {
                throw $e;
            }

            return $this->toolResult(['error' => 'invalid_arguments', 'message' => $e->getMessage()], true);
        } catch (\Throwable $e) {
            return $this->toolResult(['error' => 'internal_error', 'message' => 'Unexpected error: ' . $e->getMessage()], true);
        }
    }

    /** @param array<string,mixed> $args @return array<string,mixed> */
    private function preview(array $args): array
    {
        $path = $this->filePath($args);
        $prune = (bool) ($args['prune'] ?? true);
        $problems = [];
        $more = 0;
        $report = $this->service()->dryRun($path, new ImportOptions($prune), function (array $row) use (&$problems, &$more): void {
            if (!in_array($row['action'], ['skip', 'conflict'], true)) {
                return;
            }
            if (count($problems) < self::SAMPLE_ROWS) {
                $problems[] = ['row' => $row['line'], 'file_line' => $row['file_line'], 'action' => $row['action'], 'reason' => $row['reason'], 'detail' => $row['detail']];
            } else {
                $more++;
            }
        });

        $this->prune();
        $token = bin2hex(random_bytes(16));
        $this->tokens[$token] = ['sha' => (string) hash_file('sha256', $path), 'prune' => $prune, 'expires' => time() + self::TOKEN_TTL];

        return $this->toolResult([
            'token' => $token,
            'summary' => $this->summary($report),
            'problem_rows' => $problems,
            'problem_rows_not_shown' => $more,
            'next_step' => 'Review this preview, then call apply_import with the same file and this token.',
        ]);
    }

    /** @param array<string,mixed> $args @return array<string,mixed> */
    private function apply(array $args): array
    {
        $path = $this->filePath($args);
        $token = (string) ($args['token'] ?? '');
        $this->prune();
        $grant = $this->tokens[$token] ?? null;
        if ($token === '' || $grant === null) {
            return $this->toolResult(['error' => 'preview_required', 'message' => 'No valid token. Call preview_import for this file first and review the result.'], true);
        }
        if (!hash_equals($grant['sha'], (string) hash_file('sha256', $path))) {
            return $this->toolResult(['error' => 'token_mismatch', 'message' => 'This token was issued for different file content. Run preview_import again.'], true);
        }
        unset($this->tokens[$token]); // single use, even if the apply below fails

        $report = $this->service()->apply($path, new ImportOptions($grant['prune'], (bool) ($args['allow_large_prune'] ?? false)));

        return $this->toolResult(['applied' => true, 'summary' => $this->summary($report)]);
    }

    /** @return array<string,mixed> */
    private function summary(ImportReport $r): array
    {
        $a = $r->toArray();

        return [
            'total_rows' => $a['total_rows'],
            'actions' => $a['actions'],
            'reasons' => $a['reasons'],
            'prune_enabled' => $a['prune'],
            'enrolments_to_remove' => $a['removals'],
            'removal_sample' => array_slice($a['removal_sample'], 0, 20),
            'prune_blocked' => $a['prune_blocked'],
            'removed' => $a['removed'],
        ];
    }

    /** @param array<string,mixed> $args */
    private function filePath(array $args): string
    {
        $file = $args['file'] ?? null;
        if (!is_string($file) || $file === '') {
            throw new \InvalidArgumentException('"file" is required.');
        }
        $real = realpath($file);
        if ($real === false || !is_file($real) || !is_readable($real)) {
            throw new \InvalidArgumentException('File not found or not readable: ' . $file);
        }

        return $real;
    }

    private function prune(): void
    {
        $now = time();
        $this->tokens = array_filter($this->tokens, static fn(array $t): bool => $t['expires'] > $now);
    }

    private function service(): ImportService
    {
        return new ImportService(Database::connect($this->config), $this->config);
    }

    /** @param array<string,mixed> $data @return array<string,mixed> */
    private function toolResult(array $data, bool $isError = false): array
    {
        return [
            'content' => [['type' => 'text', 'text' => json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)]],
            'isError' => $isError,
        ];
    }
}
