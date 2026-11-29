<?php

declare(strict_types=1);

namespace kissj\Participant\DTO;

readonly class ParticipantApiSubcampsDTO
{
    /**
     * @param list<ParticipantApiSubcampDTO> $subcamps
     */
    public function __construct(
        public array $subcamps,
    ) {
    }
}
