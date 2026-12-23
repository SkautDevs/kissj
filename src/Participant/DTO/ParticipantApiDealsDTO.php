<?php

declare(strict_types=1);

namespace kissj\Participant\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ParticipantApiDealsDTO
{
    /**
     * @param list<ParticipantApiDealDTO> $deals
     */
    public function __construct(
        #[OA\Property(schema: new OA\Schema(
            description: 'Deals the event offers to any role, also those that everybody has finished.'
                . ' Empty after the last day of the event.',
        ))]
        public array $deals,
    ) {
    }
}
