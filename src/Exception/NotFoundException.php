<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

final class NotFoundException extends SyncException
{
    public int $exitCode = 1;
    public string $errorCode = 'not_found';
    public int $httpStatus = 404;
}
