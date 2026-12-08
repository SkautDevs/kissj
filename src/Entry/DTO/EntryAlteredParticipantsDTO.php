<?php

declare(strict_types=1);

namespace kissj\Entry\DTO;

use kissj\Entry\EntryStatus;
use OpenApi\Spec as OA;

#[OA\Schema]
readonly class EntryAlteredParticipantsDTO
{
    /**
     * @param list<int> $alteredParticipantIds
     */
    public function __construct(
        #[OA\Property(schema: new OA\Schema(
            description: 'Entry status the group members were moved to, depends on whether the route made an entry'
                . ' or a leave.',
            type: 'string',
            enum: ['valid', 'left'],
        ))]
        public EntryStatus $status,
        #[OA\Property(schema: new OA\Schema(
            description: 'Identifiers of the group members that were changed, empty when nobody needed a change.',
        ))]
        public array $alteredParticipantIds,
    ) {
    }
}
