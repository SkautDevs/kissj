<?php

declare(strict_types=1);

namespace kissj\Programme\Import;

readonly class ProgrammeImportChange
{
    public function __construct(
        public string $field,
        public string $old,
        public string $new,
    ) {
    }
}
