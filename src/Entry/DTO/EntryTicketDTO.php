<?php

declare(strict_types=1);

namespace kissj\Entry\DTO;

use kissj\Entry\EntryStatus;
use OpenApi\Spec as OA;

#[OA\Schema]
readonly class EntryTicketDTO
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(description: 'Human readable name of the event of the participant.'))]
        public string $eventName,
        #[OA\Property(schema: new OA\Schema(description: 'Full name of the participant, plain text.'))]
        public string $fullName,
        #[OA\Property(schema: new OA\Schema(description: 'Email of the participant, null when none.'), required: true)]
        public ?string $email,
        #[OA\Property(schema: new OA\Schema(
            description: 'Age in whole years on the first day of the event, null when the birth date is unknown.',
        ), required: true)]
        public ?int $ageAtEventStart,
        #[OA\Property(schema: new OA\Schema(
            description: 'Translated t-shirt shape, null when the participant has no t-shirt.',
        ), required: true)]
        public ?string $tshirtShape,
        #[OA\Property(schema: new OA\Schema(
            description: 'Translated t-shirt size, null when the participant has no t-shirt.',
        ), required: true)]
        public ?string $tshirtSize,
        #[OA\Property(schema: new OA\Schema(
            description: 'Whether this scan is the first entry of the participant or a repeated one.',
            type: 'string',
            enum: ['valid', 'used'],
        ))]
        public EntryStatus $status,
        #[OA\Property(schema: new OA\Schema(
            description: 'Time the participant entered as an ISO 8601 (Atom) timestamp.',
            format: 'date-time',
        ))]
        public string $entryDateTime,
    ) {
    }
}
