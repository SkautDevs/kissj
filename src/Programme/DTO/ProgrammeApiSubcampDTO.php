<?php

declare(strict_types=1);

namespace kissj\Programme\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ProgrammeApiSubcampDTO
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(description: 'Subcamp code, as in targetSubcamps.'))]
        public string $code,
        #[OA\Property(schema: new OA\Schema(
            description: 'Name of the subcamp in the language of the request.',
        ))]
        public string $name,
    ) {
    }
}
