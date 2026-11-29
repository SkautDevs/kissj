<?php

declare(strict_types=1);

namespace kissj\Participant\DTO;

readonly class ParticipantApiRolesDTO
{
    /**
     * @param list<ParticipantApiRoleDTO> $roles
     */
    public function __construct(
        public array $roles,
    ) {
    }
}
