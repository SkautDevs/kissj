<?php

declare(strict_types=1);

namespace kissj\Programme\Import;

readonly class ProgrammeImportProblem
{
    public function __construct(
        public int $rowNumber,
        public ProgrammeImportProblemType $type,
        public string $value,
    ) {
    }
}
