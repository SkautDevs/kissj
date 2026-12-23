<?php

declare(strict_types=1);

namespace kissj\Programme\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ProgrammeApiProgrammeOccupancyDTO
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(description: 'Programme identifier.'))]
        public int $id,
        #[OA\Property(schema: new OA\Schema(description: 'Number of participants the programme has room for.'))]
        public int $capacity,
        #[OA\Property(schema: new OA\Schema(
            description: 'Number of enrolments, above the capacity when an admin assigned participants over it.',
        ))]
        public int $enrolled,
    ) {
    }
}
