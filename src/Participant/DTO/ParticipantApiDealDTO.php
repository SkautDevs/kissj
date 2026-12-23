<?php

declare(strict_types=1);

namespace kissj\Participant\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ParticipantApiDealDTO
{
    /**
     * @param list<int> $participantIds
     */
    public function __construct(
        #[OA\Property(schema: new OA\Schema(description: 'Deal slug.'))]
        public string $slug,
        #[OA\Property(schema: new OA\Schema(
            description: 'Czech name of the deal, whatever the language of the request.',
        ))]
        public string $name,
        #[OA\Property(schema: new OA\Schema(
            description: 'Identifiers of the participants who are offered the deal and have not finished it,'
                . ' ascending.',
            items: new OA\Schema(type: 'integer'),
        ))]
        public array $participantIds,
    ) {
    }
}
