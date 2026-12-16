<?php

declare(strict_types=1);

namespace EnrolmentSync\Exception;

final class PruneBlockedException extends SyncException
{
    public int $exitCode = 4;
    public string $errorCode = 'prune_blocked';
    public int $httpStatus = 409;
}
