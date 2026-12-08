<?php

declare(strict_types=1);

namespace kissj\Programme\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ProgrammeApiOkDTO
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(description: 'Always true.', enum: [true]))]
        public bool $ok,
    ) {
    }
}
