<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

final class DatabaseException extends SyncException
{
    public int $exitCode = 1;
    public string $errorCode = 'database_error';
    public int $httpStatus = 503;
}
