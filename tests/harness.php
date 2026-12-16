<?php

declare(strict_types=1);

/** Tiny test harness: no dependencies, so tests run anywhere PHP runs. */

namespace Tests;

final class Harness
{
    /** @var list<array{string,callable}> */
    public static array $tests = [];
    public static int $assertions = 0;
}

function test(string $name, callable $fn): void
{
    Harness::$tests[] = [$name, $fn];
}

final class AssertionFailed extends \Exception
{
}

function fail(string $message): never
{
    throw new AssertionFailed($message);
}

function export(mixed $v): string
{
    return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: var_export($v, true);
}

function assertSame(mixed $expected, mixed $actual, string $msg = ''): void
{
    Harness::$assertions++;
    if ($expected !== $actual) {
        fail(($msg !== '' ? $msg . ': ' : '') . 'expected ' . export($expected) . ' but got ' . export($actual));
    }
}

function assertTrue(mixed $cond, string $msg = 'expected true'): void
{
    Harness::$assertions++;
    if ($cond !== true) {
        fail($msg);
    }
}

function assertContains(string $needle, string $haystack, string $msg = ''): void
{
    Harness::$assertions++;
    if (!str_contains($haystack, $needle)) {
        fail(($msg !== '' ? $msg . ': ' : '') . sprintf('"%s" not found in "%s"', $needle, $haystack));
    }
}

function assertThrows(string $class, callable $fn, ?string $messageContains = null): \Throwable
{
    Harness::$assertions++;
    try {
        $fn();
    } catch (\Throwable $e) {
        if (!$e instanceof $class) {
            fail(sprintf('expected %s but %s was thrown: %s', $class, $e::class, $e->getMessage()));
        }
        if ($messageContains !== null && !str_contains($e->getMessage(), $messageContains)) {
            fail(sprintf('exception message "%s" does not contain "%s"', $e->getMessage(), $messageContains));
        }

        return $e;
    }
    fail('expected ' . $class . ' but nothing was thrown');
}

function tempFile(string $contents, string $suffix = '.csv'): string
{
    $path = tempnam(sys_get_temp_dir(), 'sync') ?: fail('tempnam failed');
    $new = $path . $suffix;
    rename($path, $new);
    file_put_contents($new, $contents);
    register_shutdown_function(static function () use ($new): void {
        if (is_file($new)) {
            @unlink($new);
        }
    });

    return $new;
}

const HEADER = 'email,first_name,last_name,course_code,role,starts_at,ends_at,status,source_updated_at';

/**
 * Build a CSV: each row is a comma-separated string of the 9 columns.
 *
 * @param list<string> $rows
 */
function csv(array $rows, string $header = HEADER): string
{
    return $header . "\r\n" . implode("\r\n", $rows) . "\r\n";
}

/** A valid row, overridable by column name. */
function row(array $o = []): string
{
    $d = [
        'email' => 'a@example.com', 'first_name' => 'Ann', 'last_name' => 'Lee', 'course_code' => 'CS101',
        'role' => 'student', 'starts_at' => '2026-03-01T09:00:00', 'ends_at' => '2026-11-01T17:00:00',
        'status' => 'active', 'source_updated_at' => '2026-02-01T08:00:00',
    ];

    return implode(',', array_values(array_replace($d, $o)));
}

function run(?string $filter): int
{
    $failed = 0;
    $skipped = 0;
    foreach (Harness::$tests as [$name, $fn]) {
        if ($filter !== null && !str_contains($name, $filter)) {
            continue;
        }
        try {
            $fn();
            echo "  ok   $name\n";
        } catch (SkipTest $s) {
            $skipped++;
            echo "  skip $name ({$s->getMessage()})\n";
        } catch (\Throwable $e) {
            $failed++;
            echo "  FAIL $name\n       " . str_replace("\n", "\n       ", $e->getMessage()) . "\n";
            if (!$e instanceof AssertionFailed) {
                echo '       at ' . $e->getFile() . ':' . $e->getLine() . "\n";
            }
        }
    }
    printf("\n%d tests, %d assertions, %d failed, %d skipped\n", count(Harness::$tests), Harness::$assertions, $failed, $skipped);

    return $failed === 0 ? 0 : 1;
}

final class SkipTest extends \Exception
{
}
