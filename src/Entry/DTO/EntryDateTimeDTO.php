<?php

declare(strict_types=1);

namespace kissj\Entry\DTO;

use kissj\Entry\EntryStatus;
use OpenApi\Spec as OA;

#[OA\Schema]
readonly class EntryDateTimeDTO
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(
            description: 'Answered by entry-participant-from-web-app when an earlier entry exists and by'
                . ' leave-participant-from-web-app when a leave exists.',
            type: 'string',
            enum: ['used', 'valid'],
        ))]
        public EntryStatus $status,
        #[OA\Property(schema: new OA\Schema(
            description: 'Time the participant entered as an ISO 8601 (Atom) timestamp, null when answering a leave.',
            format: 'date-time',
        ), required: true)]
        public ?string $entryDateTime,
    ) {
    }
}
