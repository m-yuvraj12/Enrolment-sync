<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

use EnrolmentSync\Cli\RejectsWriter;
use EnrolmentSync\Config;
use EnrolmentSync\Database;
use EnrolmentSync\Exception\FileException;
use EnrolmentSync\Exception\NotFoundException;
use EnrolmentSync\Exception\SyncException;
use EnrolmentSync\Exception\UsageException;
use EnrolmentSync\Import\ImportOptions;
use EnrolmentSync\Import\ImportService;

/**
 * A deliberately small JSON API over the same ImportService the CLI uses.
 *
 *   GET  /api/health
 *   POST /api/previews                 multipart: file, prune=1|0   -> summary (nothing is written)
 *   GET  /api/previews/{id}            summary
 *   GET  /api/previews/{id}/rows       ?action=&reason=&q=&page=&per_page=
 *   GET  /api/previews/{id}/rejects.csv
 *   POST /api/previews/{id}/apply      json: {"allow_large_prune":bool}
 */
final class Application
{
    public function __construct(private readonly Config $config)
    {
    }

    /**
     * @param array<string,mixed> $server
     * @param array<string,mixed> $query
     * @param array<string,mixed> $post
     * @param array<string,mixed> $files
     */
    public function handle(array $server, array $query, array $post, array $files, string $body): void
    {
        try {
            $method = strtoupper((string) ($server['REQUEST_METHOD'] ?? 'GET'));
            $path = rtrim((string) parse_url((string) ($server['REQUEST_URI'] ?? '/'), PHP_URL_PATH), '/') ?: '/';

            if ($path === '/api/health' && $method === 'GET') {
                $this->json(['status' => 'ok']);

                return;
            }
            if ($path === '/api/previews' && $method === 'POST') {
                $this->createPreview($post, $files);

                return;
            }
            if (preg_match('#^/api/previews/([^/]+)(?:/(rows|rejects\.csv|apply))?$#', $path, $m)) {
                $id = $m[1];
                $sub = $m[2] ?? '';
                if ($sub === '' && $method === 'GET') {
                    $this->json($this->service()->getPreview($id));

                    return;
                }
                if ($sub === 'rows' && $method === 'GET') {
                    $this->rows($id, $query);

                    return;
                }
                if ($sub === 'rejects.csv' && $method === 'GET') {
                    $this->rejects($id);

                    return;
                }
                if ($sub === 'apply' && $method === 'POST') {
                    $data = $body !== '' ? json_decode($body, true) : [];
                    if (!is_array($data)) {
                        throw new UsageException('Request body must be a JSON object.');
                    }
                    $report = $this->service()->applyPreview($id, (bool) ($data['allow_large_prune'] ?? false));
                    $this->json($report->toArray());

                    return;
                }
            }
            if (str_starts_with($path, '/api/')) {
                throw new NotFoundException('No such endpoint.');
            }
            $this->json(['error' => ['code' => 'not_found', 'message' => 'Not found']], 404);
        } catch (SyncException $e) {
            $this->json(['error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]], $e->httpStatus);
        } catch (\Throwable $e) {
            error_log('Unhandled: ' . $e);
            $this->json(['error' => ['code' => 'internal_error', 'message' => 'Unexpected server error.']], 500);
        }
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $files */
    private function createPreview(array $post, array $files): void
    {
        $file = $files['file'] ?? null;
        if (!is_array($file) || !isset($file['error'])) {
            throw new UsageException('Upload a CSV file in the "file" field.');
        }
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $msg = match ($file['error']) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is larger than the server allows (upload_max_filesize / post_max_size).',
                UPLOAD_ERR_NO_FILE => 'No file was uploaded.',
                default => 'The upload failed (code ' . $file['error'] . '). Try again.',
            };
            throw new FileException($msg);
        }
        if (!is_uploaded_file((string) $file['tmp_name'])) {
            throw new FileException('Invalid upload.');
        }
        $prune = !isset($post['prune']) || filter_var($post['prune'], FILTER_VALIDATE_BOOLEAN);
        $report = $this->service()->createPreview((string) $file['tmp_name'], (string) $file['name'], new ImportOptions($prune));
        $this->json($this->service()->getPreview($report->batchId), 201);
    }

    /** @param array<string,mixed> $q */
    private function rows(string $id, array $q): void
    {
        $perPage = max(1, min(500, (int) ($q['per_page'] ?? 100)));
        $page = max(1, (int) ($q['page'] ?? 1));
        $filters = [];
        foreach (['action', 'reason', 'q'] as $k) {
            if (isset($q[$k]) && is_string($q[$k]) && $q[$k] !== '') {
                $filters[$k] = $q[$k];
            }
        }
        $result = $this->service()->previewRows($id, $filters, $perPage, ($page - 1) * $perPage);
        $this->json($result + ['page' => $page, 'per_page' => $perPage]);
    }

    private function rejects(string $id): void
    {
        $service = $this->service();
        $header = $service->previewHeader($id);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="rejects.csv"');
        $out = fopen('php://output', 'wb');
        $writer = new RejectsWriter($out, $header);
        foreach ($service->rejects($id) as $row) {
            $writer->add($row);
        }
        fclose($out);
    }

    private function service(): ImportService
    {
        static $service = null;

        return $service ??= new ImportService(Database::connect($this->config), $this->config);
    }

    /** @param array<string,mixed> $data */
    private function json(array $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
    }
}
