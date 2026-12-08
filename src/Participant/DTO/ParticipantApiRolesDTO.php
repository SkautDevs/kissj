<?php

declare(strict_types=1);

namespace kissj\Participant\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ParticipantApiRolesDTO
{
    /**
     * @param list<ParticipantApiRoleDTO> $roles
     */
    public function __construct(
        #[OA\Property(schema: new OA\Schema(
            description: 'Roles that have participants, in the order pl, tl, tp, ist, guest, ot, ttl.',
        ))]
        public array $roles,
    ) {
    }
}
