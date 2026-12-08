<?php

declare(strict_types=1);

namespace kissj\Programme\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ProgrammeApiEnrolmentWindowDTO
{
    public function __construct(
        #[OA\Property(
            schema: new OA\Schema(
                description: 'Start of the enrolment window as an ISO 8601 (Atom) timestamp, null when not set.',
                format: 'date-time',
            ),
            required: true,
        )]
        public ?string $start,
        #[OA\Property(
            schema: new OA\Schema(
                description: 'End of the enrolment window as an ISO 8601 (Atom) timestamp, null when not set.',
                format: 'date-time',
            ),
            required: true,
        )]
        public ?string $end,
    ) {
    }
}
