<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

use EnrolmentSync\Config;
use EnrolmentSync\Csv\CsvReader;
use EnrolmentSync\Database;
use EnrolmentSync\Exception\FileException;
use EnrolmentSync\Exception\SyncException;
use EnrolmentSync\Exception\UsageException;
use EnrolmentSync\Import\ImportOptions;
use EnrolmentSync\Import\ImportReport;
use EnrolmentSync\Import\ImportService;
use EnrolmentSync\Schema;
use EnrolmentSync\Validation\RowValidator;

final class Application
{
    private const USAGE = <<<'TXT'
Usage:
  php bin/sync import --file <csv> [--dry-run] [--format=json|text] [--no-prune]
                      [--allow-large-prune] [--rejects=<path>] [--verbose]
  php bin/sync create-schema

Exit codes: 0 ok, 1 error, 2 bad usage, 3 another import is running, 4 delete safety limit hit
TXT;

    /** @param resource $stdout @param resource $stderr */
    public function __construct(private readonly Config $config, private $stdout = STDOUT, private $stderr = STDERR)
    {
    }

    /** @param list<string> $argv arguments after the script name */
    public function run(array $argv): int
    {
        try {
            $command = $argv[0] ?? '';
            if ($command === '' || in_array($command, ['help', '--help', '-h'], true)) {
                fwrite($command === '' ? $this->stderr : $this->stdout, self::USAGE . "\n");

                return $command === '' ? 2 : 0;
            }

            return match ($command) {
                'import' => $this->import(array_slice($argv, 1)),
                'create-schema' => $this->createSchema(array_slice($argv, 1)),
                default => throw new UsageException(sprintf('Unknown command "%s".', $command)),
            };
        } catch (SyncException $e) {
            fwrite($this->stderr, 'Error: ' . $e->getMessage() . "\n");
            if ($e instanceof UsageException) {
                fwrite($this->stderr, "\n" . self::USAGE . "\n");
            }

            return $e->exitCode;
        } catch (\Throwable $e) {
            fwrite($this->stderr, 'Unexpected error: ' . $e->getMessage() . "\n");

            return 1;
        }
    }

    /** @param list<string> $args */
    private function createSchema(array $args): int
    {
        if ($args !== []) {
            throw new UsageException('create-schema takes no arguments.');
        }
        Schema::ensure(Database::connect($this->config));
        fwrite($this->stdout, "Schema is ready.\n");

        return 0;
    }

    /** @param list<string> $args */
    private function import(array $args): int
    {
        $o = $this->parse($args);
        $service = new ImportService(Database::connect($this->config), $this->config);
        $options = new ImportOptions($o['prune'], $o['allow_large_prune']);
        $json = $o['format'] === 'json';

        if (!is_file($o['file']) || !is_readable($o['file'])) {
            throw new FileException(sprintf('Cannot read file: %s', $o['file']));
        }

        $rejects = null;
        $rejectsWriter = null;
        if ($o['rejects'] !== null) {
            $rejects = @fopen($o['rejects'], 'wb');
            if ($rejects === false) {
                throw new FileException(sprintf('Cannot write rejects file: %s', $o['rejects']));
            }
            $rejectsWriter = new RejectsWriter($rejects, (new CsvReader($o['file'], RowValidator::REQUIRED_COLUMNS))->header());
        }

        $first = true;
        $onRow = function (array $row) use ($json, $o, &$first, $rejectsWriter): void {
            if ($rejectsWriter !== null && RejectsWriter::isReject($row)) {
                $rejectsWriter->add($row);
            }
            if ($json) {
                // Streamed so 200k rows never sit in memory. Exactly {"rows":[{"line":..,"action":..,"reason":..}]}.
                fwrite($this->stdout, ($first ? '{"rows":[' : ',') . json_encode(
                    ['line' => $row['line'], 'action' => $row['action'], 'reason' => $row['reason']],
                ));
                $first = false;

                return;
            }
            if (in_array($row['action'], ['skip', 'conflict'], true)) {
                fwrite($this->stdout, $this->rowLine($row) . "\n");
            } elseif ($o['verbose']) {
                fwrite($this->stdout, $this->rowLine($row) . "\n");
            }
        };

        if (!$json) {
            fwrite($this->stdout, ($o['dry_run'] ? 'DRY RUN - nothing will be written.' : 'Importing') . ' ' . $o['file'] . "\n\n");
        }

        $report = $o['dry_run']
            ? $service->dryRun($o['file'], $options, $onRow)
            : $service->apply($o['file'], $options, $onRow);

        if ($json) {
            fwrite($this->stdout, ($first ? '{"rows":[' : '') . "]}\n");
        } else {
            $this->summary($report, $o['dry_run']);
        }

        if ($rejects !== null) {
            fclose($rejects);
            fwrite($this->stderr, sprintf("Wrote %s\n", $o['rejects']));
        }

        return 0;
    }

    private function rowLine(array $row): string
    {
        return sprintf(
            'row %d (file line %d): %s %s - %s',
            $row['line'],
            $row['file_line'],
            $row['action'],
            $row['reason'],
            $row['detail'],
        );
    }

    private function summary(ImportReport $r, bool $dry): void
    {
        $out = $this->stdout;
        fwrite($out, sprintf("\n%s %d rows\n", $dry ? 'Would process' : 'Processed', $r->totalRows));
        foreach (ImportReport::ACTIONS as $a) {
            fwrite($out, sprintf("  %-10s %d\n", $a, $r->count($a)));
        }
        foreach ($r->byReason as $key => $n) {
            [$action, $reason] = explode(':', $key);
            if (in_array($action, ['skip', 'conflict'], true)) {
                fwrite($out, sprintf("    %s / %s: %d\n", $action, $reason, $n));
            }
        }
        if ($r->prune) {
            fwrite($out, sprintf("\nEnrolments %s because the file no longer lists them: %d\n", $dry ? 'that would be deleted' : 'deleted', $dry ? $r->removals : ($r->removed ?? 0)));
            foreach (array_slice($r->removalSample, 0, 10) as $g) {
                fwrite($out, sprintf("  - %s in %s (%s)\n", $g['email'], $g['course_code'], $g['role']));
            }
            if ($r->removals > 10) {
                fwrite($out, sprintf("  ... and %d more\n", $r->removals - 10));
            }
            if ($dry && $r->pruneBlocked !== null) {
                fwrite($out, "\nWARNING: " . $r->pruneBlocked . "\n         A real import would refuse unless run with --allow-large-prune.\n");
            }
        }
        fwrite($out, "\n" . ($dry ? "Dry run complete; the database was not modified.\n" : "Import complete.\n"));
    }

    /**
     * @param list<string> $args
     * @return array{file:string,dry_run:bool,format:string,prune:bool,allow_large_prune:bool,rejects:?string,verbose:bool}
     */
    private function parse(array $args): array
    {
        $o = ['file' => '', 'dry_run' => false, 'format' => 'text', 'prune' => true, 'allow_large_prune' => false, 'rejects' => null, 'verbose' => false];
        $valueFlags = ['--file' => 'file', '--format' => 'format', '--rejects' => 'rejects'];
        $boolFlags = ['--dry-run' => ['dry_run', true], '--no-prune' => ['prune', false], '--allow-large-prune' => ['allow_large_prune', true], '--verbose' => ['verbose', true], '-v' => ['verbose', true]];

        for ($i = 0; $i < count($args); $i++) {
            $arg = $args[$i];
            $name = $arg;
            $value = null;
            if (str_starts_with($arg, '--') && str_contains($arg, '=')) {
                [$name, $value] = explode('=', $arg, 2);
            }
            if (isset($boolFlags[$name])) {
                if ($value !== null) {
                    throw new UsageException(sprintf('Option %s does not take a value.', $name));
                }
                $o[$boolFlags[$name][0]] = $boolFlags[$name][1];
            } elseif (isset($valueFlags[$name])) {
                if ($value === null) {
                    $value = $args[++$i] ?? null;
                    if ($value === null || str_starts_with($value, '--')) {
                        throw new UsageException(sprintf('Option %s needs a value.', $name));
                    }
                }
                $o[$valueFlags[$name]] = $value;
            } else {
                throw new UsageException(sprintf('Unknown option or argument "%s".', $arg));
            }
        }

        if ($o['file'] === '') {
            throw new UsageException('Option --file is required.');
        }
        if (!in_array($o['format'], ['json', 'text'], true)) {
            throw new UsageException(sprintf('Invalid --format "%s"; use json or text.', $o['format']));
        }

        return $o;
    }
}
