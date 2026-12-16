<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

/** Base class for every error we expect and report cleanly to the user. */
class SyncException extends \RuntimeException
{
    /** Process exit code used by the CLI. */
    public int $exitCode = 1;

    /** Machine readable code used by the HTTP API and MCP server. */
    public string $errorCode = 'error';

    /** HTTP status used by the API. */
    public int $httpStatus = 500;
}
