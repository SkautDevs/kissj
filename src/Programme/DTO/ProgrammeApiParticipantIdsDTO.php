<?php

declare(strict_types=1);

namespace kissj\Programme\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ProgrammeApiParticipantIdsDTO
{
    /**
     * @param list<int> $participantIds
     */
    public function __construct(
        #[OA\Property(schema: new OA\Schema(
            description: 'Identifiers of the participants who attend the programme.',
            items: new OA\Schema(type: 'integer'),
        ))]
        public array $participantIds,
    ) {
    }
}
