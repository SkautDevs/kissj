<?php

declare(strict_types=1);

namespace kissj\Programme\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ProgrammeApiEnrolmentsDTO
{
    /**
     * @param list<ProgrammeApiParticipantEnrolmentsDTO> $participants
     */
    public function __construct(
        #[OA\Property(schema: new OA\Schema(
            description: 'Paid participants of the event with their own login, also those without an enrolment,'
                . ' ascending by identifier.',
        ))]
        public array $participants,
    ) {
    }
}
