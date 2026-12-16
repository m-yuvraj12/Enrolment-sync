<?php

declare(strict_types=1);

require __DIR__ . '/../src/autoload.php';

use EnrolmentSync\Config;
use EnrolmentSync\Http\Application;

// Run with: php -S 0.0.0.0:8080 -t public public/index.php
(new Application(Config::fromEnv()))->handle(
    $_SERVER,
    $_GET,
    $_POST,
    $_FILES,
    (string) file_get_contents('php://input'),
);
