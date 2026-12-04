<?php

declare(strict_types=1);

namespace kissj\Programme\Import;

readonly class ProgrammeImportMissingSectionRow
{
    public function __construct(
        public int $rowNumber,
        public string $programmeName,
    ) {
    }
}
