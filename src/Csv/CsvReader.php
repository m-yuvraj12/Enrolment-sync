<?php

declare(strict_types=1);

namespace EnrolmentSync\Csv;

use EnrolmentSync\Exception\FileException;

/**
 * Streams a CSV file one record at a time (constant memory).
 *
 * Handles the mess real exports contain: UTF-8 BOM, ; or tab delimiters,
 * legacy Windows-1252 bytes, quoted newlines, blank lines, short/long rows.
 *
 * Each yielded item:
 *   line      1-based data row number (header excluded, blank lines not counted)
 *   file_line physical line in the file where the record starts (header is 1)
 *   raw       original fields, in file order
 *   record    header-name => value map, or null if the row is malformed
 *   error     reason the row is malformed, or null
 */
final class CsvReader
{
    private const DELIMITERS = [',', ';', "\t", '|'];
    /** Longest quoted field (in physical lines) we are willing to join before calling the row malformed. */
    private const MAX_CONTINUATION_LINES = 50;

    /** @var resource */
    private $handle;
    /** @var list<string> */
    private array $header = [];
    private string $delimiter = ',';
    private int $physicalLine = 0;

    /**
     * @param list<string> $requiredColumns
     */
    public function __construct(private readonly string $path, private readonly array $requiredColumns)
    {
        if ($path === '' || !is_file($path)) {
            throw new FileException(sprintf('File not found: %s', $path));
        }
        if (!is_readable($path)) {
            throw new FileException(sprintf('File is not readable: %s', $path));
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new FileException(sprintf('Cannot open file: %s', $path));
        }
        $this->handle = $handle;
        $this->readHeader();
    }

    public function __destruct()
    {
        if (is_resource($this->handle)) {
            fclose($this->handle);
        }
    }

    /** @return list<string> */
    public function header(): array
    {
        return $this->header;
    }

    private function readHeader(): void
    {
        $bom = fread($this->handle, 4);
        if ($bom === false || $bom === '') {
            throw new FileException('File is empty.');
        }
        if (str_starts_with($bom, "\xFF\xFE") || str_starts_with($bom, "\xFE\xFF")) {
            throw new FileException('File is UTF-16 encoded; please export it as UTF-8.');
        }
        rewind($this->handle);
        if (str_starts_with($bom, "\xEF\xBB\xBF")) {
            fseek($this->handle, 3);
        }

        $line = false;
        while (($candidate = fgets($this->handle)) !== false) {
            $this->physicalLine++;
            if (trim($candidate) !== '') {
                $line = $candidate;
                break;
            }
        }
        if ($line === false) {
            throw new FileException('File has no header row.');
        }

        $line = self::toUtf8($line);
        $this->delimiter = self::sniffDelimiter($line);
        $names = array_map(
            static fn(?string $n): string => strtolower(trim((string) $n, " \t\r\n\xEF\xBB\xBF\"")),
            str_getcsv(rtrim($line, "\r\n"), $this->delimiter, '"', ''),
        );

        $dupes = array_keys(array_filter(array_count_values($names), static fn(int $c): bool => $c > 1));
        if ($dupes !== []) {
            throw new FileException('Duplicate column(s) in header: ' . implode(', ', $dupes));
        }
        $missing = array_values(array_diff($this->requiredColumns, $names));
        if ($missing !== []) {
            throw new FileException(sprintf(
                'Header is missing required column(s): %s. Found: %s',
                implode(', ', $missing),
                implode(', ', $names),
            ));
        }
        $this->header = $names;
    }

    /** @return \Generator<int, array{line:int,file_line:int,raw:list<string>,record:?array<string,string>,error:?string}> */
    public function rows(): \Generator
    {
        $line = 0;
        $width = count($this->header);

        while (true) {
            $this->physicalLine++;
            $start = $this->physicalLine;
            $buf = fgets($this->handle);
            if ($buf === false) {
                return;
            }
            if (trim($buf) === '') {
                continue; // blank line
            }

            $error = null;
            // A quote left open means the field continues on the next physical line.
            if (substr_count($buf, '"') % 2 === 1) {
                $resume = ftell($this->handle);
                $extra = 0;
                $joined = $buf;
                while (substr_count($joined, '"') % 2 === 1 && ($more = fgets($this->handle)) !== false) {
                    $joined .= $more;
                    $extra++;
                    if ($extra > self::MAX_CONTINUATION_LINES) {
                        break;
                    }
                }
                if (substr_count($joined, '"') % 2 === 1) {
                    // Never closed: treat just this physical line as the bad row and carry on after it.
                    fseek($this->handle, (int) $resume);
                    $error = 'unterminated quoted field';
                } else {
                    $buf = $joined;
                    $this->physicalLine += $extra;
                }
            }

            $line++;
            $buf = self::toUtf8($buf);
            $fields = array_map(
                static fn(?string $f): string => (string) $f,
                str_getcsv(rtrim($buf, "\r\n"), $this->delimiter, '"', ''),
            );

            $record = null;
            if ($error === null && count($fields) !== $width) {
                $error = sprintf('expected %d columns but found %d', $width, count($fields));
            }
            if ($error === null) {
                $record = array_combine($this->header, $fields);
            }

            yield ['line' => $line, 'file_line' => $start, 'raw' => $fields, 'record' => $record, 'error' => $error];
        }
    }

    private static function sniffDelimiter(string $headerLine): string
    {
        $best = ',';
        $bestCount = 0;
        foreach (self::DELIMITERS as $d) {
            $count = substr_count($headerLine, $d);
            if ($count > $bestCount) {
                $best = $d;
                $bestCount = $count;
            }
        }

        return $best;
    }

    private static function toUtf8(string $s): string
    {
        if (mb_check_encoding($s, 'UTF-8')) {
            return $s;
        }

        // Legacy exporters commonly emit Windows-1252.
        return mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    }
}
