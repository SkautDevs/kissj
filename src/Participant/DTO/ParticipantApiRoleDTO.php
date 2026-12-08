<?php

declare(strict_types=1);

namespace kissj\Participant\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ParticipantApiRoleDTO
{
    /**
     * @param list<int> $participantIds
     */
    public function __construct(
        #[OA\Property(schema: new OA\Schema(
            description: 'Participant role, one of the roles with an own login.',
            enum: ['pl', 'tl', 'tp', 'ist', 'guest', 'ot', 'ttl'],
        ))]
        public string $role,
        #[OA\Property(schema: new OA\Schema(
            description: 'Identifiers of the participants with this role, ascending.',
            items: new OA\Schema(type: 'integer'),
        ))]
        public array $participantIds,
    ) {
    }
}
