<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class ImportOptions
{
    public function __construct(
        /** The file is the source of truth: enrolments missing from it are deleted. */
        public readonly bool $prune = true,
        /** Allow a prune that exceeds the configured safety threshold. */
        public readonly bool $allowLargePrune = false,
    ) {
    }
}
