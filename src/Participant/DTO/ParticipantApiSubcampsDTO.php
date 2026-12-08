<?php

declare(strict_types=1);

namespace kissj\Participant\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ParticipantApiSubcampsDTO
{
    /**
     * @param list<ParticipantApiSubcampDTO> $subcamps
     */
    public function __construct(
        #[OA\Property(schema: new OA\Schema(
            description: 'Subcamps that have participants, in the option order of the event.',
        ))]
        public array $subcamps,
    ) {
    }
}
