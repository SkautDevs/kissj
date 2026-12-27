<?php

declare(strict_types=1);

namespace kissj\Programme\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ProgrammeApiParticipantProgrammesDTO
{
    /**
     * @param list<ProgrammeApiProgrammeDTO> $programmes
     * @param list<ProgrammeApiOfferDTO> $offers
     * @param list<ProgrammeApiOrderDTO> $orders
     */
    public function __construct(
        #[OA\Property]
        public ProgrammeApiParticipantDTO $participant,
        #[OA\Property(schema: new OA\Schema(
            description: 'Programmes the participant is enrolled in, autoenrolled ones excluded, by start.',
        ))]
        public array $programmes,
        #[OA\Property(schema: new OA\Schema(
            description: 'Prices of the programmes that are meant for the role and subcamp of the participant and cost'
                . ' them money, by start. A programme that started is not offered. A programme that has not started is'
                . ' offered also when the participant already has it. Any other programme meant for them is free for'
                . ' them.',
        ))]
        public array $offers,
        #[OA\Property(schema: new OA\Schema(
            description: 'Orders of the programmes of the participant, at most one for each programme. An expired one'
                . ' is listed until the participant enrols in the programme again, or the programme starts or is'
                . ' deleted. An order of a member whose leader pays is listed for the member, not for the leader.',
        ))]
        public array $orders,
    ) {
    }
}
