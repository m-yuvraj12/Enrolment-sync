<?php

declare(strict_types=1);

// Usage: php tests/run.php [--filter=text]
require __DIR__ . '/../src/autoload.php';
require __DIR__ . '/harness.php';
require __DIR__ . '/support.php';
require __DIR__ . '/support2.php';

foreach (glob(__DIR__ . '/*Test.php') ?: [] as $file) {
    require $file;
}

$filter = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--filter=')) {
        $filter = substr($arg, 9);
    }
}
exit(Tests\run($filter));
