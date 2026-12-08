<?php

declare(strict_types=1);

namespace kissj\Entry\DTO;

use kissj\Entry\EntryStatus;
use OpenApi\Spec as OA;

#[OA\Schema]
readonly class EntryAlteredParticipantDTO
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(
            description: 'Entry status after the change, depends on whether the route made an entry or a leave.',
            type: 'string',
            enum: ['valid', 'left'],
        ))]
        public EntryStatus $status,
        #[OA\Property(schema: new OA\Schema(description: 'Identifier of the participant that was changed.'))]
        public int $alteredParticipantId,
    ) {
    }
}
