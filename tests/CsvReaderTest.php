<?php

declare(strict_types=1);

namespace Tests;

use EnrolmentSync\Csv\CsvReader;
use EnrolmentSync\Exception\FileException;
use EnrolmentSync\Validation\RowValidator;

function readAll(string $contents): array
{
    $r = new CsvReader(tempFile($contents), RowValidator::REQUIRED_COLUMNS);

    return iterator_to_array($r->rows(), false);
}

test('csv: BOM, CRLF, extra columns and header case/whitespace are tolerated', function () {
    $h = "\xEF\xBB\xBF Email ,First_Name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at,notes";
    $rows = readAll($h . "\r\n" . row() . ",hello\r\n");
    assertSame(1, count($rows));
    assertSame('a@example.com', $rows[0]['record']['email']);
    assertSame('hello', $rows[0]['record']['notes']);
});

test('csv: semicolon delimiter is detected', function () {
    $rows = readAll(str_replace(',', ';', csv([row()])));
    assertSame('Ann', $rows[0]['record']['first_name']);
});

test('csv: Windows-1252 bytes are converted rather than corrupting the row', function () {
    $rows = readAll(csv([row(['first_name' => "Jos\xE9"])]));
    assertSame('José', $rows[0]['record']['first_name']);
});

test('csv: blank lines are skipped and do not consume row numbers; file_line tracks the physical line', function () {
    $rows = readAll(HEADER . "\n\n" . row() . "\n\n\n" . row(['email' => 'b@example.com']) . "\n");
    assertSame([1, 2], array_column($rows, 'line'));
    assertSame([3, 6], array_column($rows, 'file_line'));
});

test('csv: quoted newlines stay inside one record', function () {
    $rows = readAll(HEADER . ",notes\n" . row() . ',"two' . "\n" . 'lines"' . "\n" . row(['email' => 'b@example.com']) . ",x\n");
    assertSame(2, count($rows));
    assertSame("two\nlines", $rows[0]['record']['notes']);
    assertSame(4, $rows[1]['file_line'], 'record 1 spans physical lines 2-3');
});

test('csv: short rows and an unterminated quote become row errors, not crashes', function () {
    $rows = readAll(HEADER . "\n" . "a@example.com,Ann\n" . 'b@example.com,"Bob,x' . "\n" . row(['email' => 'c@example.com']) . "\n");
    assertSame(3, count($rows));
    assertContains('expected 9 columns', (string) $rows[0]['error']);
    assertContains('unterminated', (string) $rows[1]['error']);
    assertSame(null, $rows[2]['error']);
});

test('csv: unusable files raise FileException with a clear message', function () {
    assertThrows(FileException::class, fn() => new CsvReader('/no/such/file.csv', []), 'not found');
    assertThrows(FileException::class, fn() => new CsvReader(tempFile(''), []), 'empty');
    assertThrows(FileException::class, fn() => new CsvReader(tempFile("email,first_name\na,b\n"), RowValidator::REQUIRED_COLUMNS), 'missing required column');
    assertThrows(FileException::class, fn() => new CsvReader(tempFile("\xFF\xFEe\x00"), []), 'UTF-16');
    assertThrows(FileException::class, fn() => new CsvReader(tempFile("email,email\n"), ['email']), 'Duplicate');
});
