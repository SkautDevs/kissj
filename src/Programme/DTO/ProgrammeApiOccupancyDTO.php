<?php

declare(strict_types=1);

namespace kissj\Programme\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ProgrammeApiOccupancyDTO
{
    /**
     * @param list<ProgrammeApiProgrammeOccupancyDTO> $programmes
     */
    public function __construct(
        #[OA\Property(schema: new OA\Schema(
            description: 'Programmes of the event one can enrol in, neither deleted, autoenrolled nor open, by start.',
        ))]
        public array $programmes,
    ) {
    }
}
