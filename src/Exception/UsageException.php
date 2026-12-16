<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

final class UsageException extends SyncException
{
    public int $exitCode = 2;
    public string $errorCode = 'usage';
    public int $httpStatus = 400;
}
