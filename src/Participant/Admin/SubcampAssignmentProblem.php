<?php

declare(strict_types=1);

namespace kissj\Participant\Admin;

readonly class SubcampAssignmentProblem
{
    public function __construct(
        public int $rowNumber,
        public SubcampAssignmentProblemType $type,
        public string $value,
    ) {
    }
}
