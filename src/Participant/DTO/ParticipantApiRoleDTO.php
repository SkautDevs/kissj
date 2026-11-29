<?php

declare(strict_types=1);

namespace kissj\Participant\DTO;

readonly class ParticipantApiRoleDTO
{
    /**
     * @param list<int> $participantIds
     */
    public function __construct(
        public string $role,
        public array $participantIds,
    ) {
    }
}
