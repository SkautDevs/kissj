<?php

declare(strict_types=1);

namespace kissj\Programme\DTO;

readonly class ProgrammeApiSubcampDTO
{
    public function __construct(
        public string $code,
        public string $name,
    ) {
    }
}
