<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

final class ImportReport
{
    public const ACTIONS = ['create', 'update', 'unchanged', 'skip', 'conflict'];

    /**
     * @param list<string> $header
     * @param array<string,int> $byAction
     * @param array<string,int> $byReason keys are "action:reason"
     * @param list<array{email:string,course_code:string,role:string}> $removalSample
     */
    public function __construct(
        public readonly string $batchId,
        public readonly array $header,
        public readonly int $totalRows,
        public readonly array $byAction,
        public readonly array $byReason,
        public readonly bool $prune,
        public readonly int $existingEnrolments,
        public readonly int $removals,
        public readonly array $removalSample,
        public readonly ?string $pruneBlocked,
        /** Set after apply: number of enrolments actually deleted. */
        public ?int $removed = null,
        public ?int $peopleRemoved = null,
        public bool $applied = false,
    ) {
    }

    public function count(string $action): int
    {
        return $this->byAction[$action] ?? 0;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        $actions = [];
        foreach (self::ACTIONS as $a) {
            $actions[$a] = $this->count($a);
        }

        return [
            'id' => $this->batchId,
            'applied' => $this->applied,
            'total_rows' => $this->totalRows,
            'actions' => $actions,
            'reasons' => $this->byReason,
            'prune' => $this->prune,
            'existing_enrolments' => $this->existingEnrolments,
            'removals' => $this->removals,
            'removal_sample' => $this->removalSample,
            'prune_blocked' => $this->pruneBlocked,
            'removed' => $this->removed,
            'people_removed' => $this->peopleRemoved,
            'header' => $this->header,
        ];
    }

    /** @param array<string,mixed> $a */
    public static function fromArray(array $a): self
    {
        return new self(
            (string) $a['id'],
            $a['header'] ?? [],
            (int) $a['total_rows'],
            $a['actions'] ?? [],
            $a['reasons'] ?? [],
            (bool) $a['prune'],
            (int) $a['existing_enrolments'],
            (int) $a['removals'],
            $a['removal_sample'] ?? [],
            $a['prune_blocked'] ?? null,
            $a['removed'] ?? null,
            $a['people_removed'] ?? null,
            (bool) ($a['applied'] ?? false),
        );
    }
}
