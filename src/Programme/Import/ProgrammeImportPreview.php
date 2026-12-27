<?php

declare(strict_types=1);

namespace kissj\Programme\Import;

readonly class ProgrammeImportPreview
{
    /**
     * @param list<ProgrammeImportProblem> $problems
     * @param list<ProgrammeImportMissingSection> $missingSections
     * @param list<ProgrammeImportRow> $creates
     * @param list<ProgrammeImportRow> $updates
     * @param list<string> $newPlaceNames
     */
    public function __construct(
        public array $problems,
        public array $missingSections,
        public array $creates,
        public array $updates,
        public int $unchangedCount,
        public array $newPlaceNames,
        public string $fingerprint,
    ) {
    }

    /**
     * @return list<ProgrammeImportRow>
     */
    public function getUpdatesDroppingPrices(): array
    {
        return array_values(array_filter(
            $this->updates,
            static fn (ProgrammeImportRow $row): bool => $row->droppedPrices !== [],
        ));
    }

    public function hasProblems(): bool
    {
        return $this->problems !== [] || $this->missingSections !== [];
    }

    public function canApply(): bool
    {
        return $this->hasProblems() === false && ($this->creates !== [] || $this->updates !== []);
    }
}
