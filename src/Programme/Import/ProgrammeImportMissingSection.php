<?php

declare(strict_types=1);

namespace kissj\Programme\Import;

readonly class ProgrammeImportMissingSection
{
    /**
     * @param list<ProgrammeImportMissingSectionRow> $rows
     */
    public function __construct(
        public string $name,
        public array $rows,
    ) {
    }
}
