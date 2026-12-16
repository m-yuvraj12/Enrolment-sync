<?php

declare(strict_types=1);

namespace EnrolmentSync\Validation;

/**
 * Result of validating one CSV record. On failure only the fields that could be normalised are set
 * (email/course are kept when usable, so a broken row for an existing enrolment does not get it pruned).
 */
final class ValidatedRow
{
    public function __construct(
        public readonly ?string $email = null,
        public readonly ?string $firstName = null,
        public readonly ?string $lastName = null,
        public readonly ?string $courseCode = null,
        public readonly ?string $role = null,
        public readonly ?string $status = null,
        public readonly ?string $startsAt = null,
        public readonly ?string $endsAt = null,
        public readonly ?string $sourceUpdatedAt = null,
        public readonly ?string $reason = null,
        public readonly ?string $detail = null,
    ) {
    }

    public function isValid(): bool
    {
        return $this->reason === null;
    }
}
