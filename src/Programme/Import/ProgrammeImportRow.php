<?php

declare(strict_types=1);

namespace kissj\Programme\Import;

use kissj\Programme\Programme;

readonly class ProgrammeImportRow
{
    /**
     * @param list<ProgrammeImportChange> $changes
     */
    public function __construct(
        public int $rowNumber,
        public ProgrammeListRow $values,
        public ?Programme $programme,
        public array $changes,
    ) {
    }
}
