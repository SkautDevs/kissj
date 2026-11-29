<?php

declare(strict_types=1);

namespace kissj\Participant\DTO;

readonly class ParticipantApiSubcampDTO
{
    /**
     * @param list<int> $participantIds
     */
    public function __construct(
        public string $subcamp,
        public array $participantIds,
    ) {
    }
}
