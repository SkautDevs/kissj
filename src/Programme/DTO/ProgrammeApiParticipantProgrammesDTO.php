<?php

declare(strict_types=1);

namespace kissj\Programme\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ProgrammeApiParticipantProgrammesDTO
{
    /**
     * @param list<ProgrammeApiProgrammeDTO> $programmes
     */
    public function __construct(
        #[OA\Property]
        public ProgrammeApiParticipantDTO $participant,
        #[OA\Property(schema: new OA\Schema(
            description: 'Programmes the participant is enrolled in, autoenrolled ones excluded, by start.',
        ))]
        public array $programmes,
    ) {
    }
}
