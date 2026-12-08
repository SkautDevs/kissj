<?php

declare(strict_types=1);

namespace kissj\Programme\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ProgrammeApiErrorDTO
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(
            description: 'Code of the refusal. notPaid: the participant has not paid. closed: the enrolment window'
                . ' is not set or now is outside it. notFound: the event has no such programme or it is deleted.'
                . ' notPossible: the programme is autoenrolled. wrongRole and wrongSubcamp: the programme is not'
                . ' meant for the role or subcamp of the participant. alreadyEnrolled and notEnrolled: the'
                . ' participant already has, or does not have, the programme. conflict: it overlaps with a programme'
                . ' of the same exclusive section the participant has. full: no capacity is left.',
            enum: [
                'notPaid',
                'closed',
                'notFound',
                'notPossible',
                'wrongRole',
                'wrongSubcamp',
                'alreadyEnrolled',
                'notEnrolled',
                'conflict',
                'full',
            ],
        ))]
        public string $error,
    ) {
    }
}
