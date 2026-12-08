<?php

declare(strict_types=1);

namespace kissj\Participant\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ParticipantApiSubcampDTO
{
    /**
     * @param list<int> $participantIds
     */
    public function __construct(
        #[OA\Property(schema: new OA\Schema(description: 'Subcamp code.'))]
        public string $subcamp,
        #[OA\Property(schema: new OA\Schema(
            description: 'Identifiers of the participants in this subcamp, ascending.',
            items: new OA\Schema(type: 'integer'),
        ))]
        public array $participantIds,
    ) {
    }
}
