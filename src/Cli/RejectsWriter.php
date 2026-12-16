<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

/** Writes rejects.csv: the original columns plus why the row was not imported. Shared by the CLI and the API. */
final class RejectsWriter
{
    /**
     * @param resource $out
     * @param list<string> $header original column names
     */
    public function __construct(private $out, private readonly array $header)
    {
        fputcsv($this->out, array_merge(['line', 'file_line', 'action', 'reason', 'detail'], $header), ',', '"', '');
    }

    /** @param array<string,mixed> $row a row from ImportService with its original fields in "raw" */
    public function add(array $row): void
    {
        $raw = array_pad(array_map('strval', $row['raw'] ?? []), count($this->header), '');
        fputcsv(
            $this->out,
            array_merge([$row['line'], $row['file_line'], $row['action'], $row['reason'], $row['detail']], $raw),
            ',',
            '"',
            '',
        );
    }

    public static function isReject(array $row): bool
    {
        return in_array($row['action'], ['skip', 'conflict'], true);
    }
}
