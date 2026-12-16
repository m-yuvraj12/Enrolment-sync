<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

final class FileException extends SyncException
{
    public int $exitCode = 1;
    public string $errorCode = 'file_error';
    public int $httpStatus = 422;
}
