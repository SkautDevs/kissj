<?php

declare(strict_types=1);

namespace kissj\Participant\Admin;

readonly class SubcampAssignmentPreview
{
    /**
     * @param list<SubcampAssignmentProblem> $problems
     * @param list<SubcampAssignmentChange> $changes
     * @param array<string, int> $headcountsBySubcamp subcamp code => people in groups after saving
     */
    public function __construct(
        public array $problems,
        public array $changes,
        public int $unchangedCount,
        public array $headcountsBySubcamp,
        public int $unassignedHeadcount,
        public string $fingerprint,
    ) {
    }

    public function hasProblems(): bool
    {
        return $this->problems !== [];
    }

    public function canApply(): bool
    {
        return $this->hasProblems() === false && $this->changes !== [];
    }
}
