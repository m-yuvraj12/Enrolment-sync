<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

final class BusyException extends SyncException
{
    public int $exitCode = 3;
    public string $errorCode = 'busy';
    public int $httpStatus = 409;
}
