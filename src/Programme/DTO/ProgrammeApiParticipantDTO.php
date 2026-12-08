<?php

declare(strict_types=1);

namespace kissj\Programme\DTO;

use kissj\Participant\ParticipantRole;
use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ProgrammeApiParticipantDTO
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(description: 'Participant identifier.'))]
        public int $id,
        #[OA\Property(
            schema: new OA\Schema(description: 'Nickname of the participant, null when none is set.'),
            required: true,
        )]
        public ?string $nickname,
        #[OA\Property(
            schema: new OA\Schema(
                description: 'Role of the participant, null when it has none.',
                enum: [ParticipantRole::class, null],
            ),
            required: true,
        )]
        public ?string $role,
        #[OA\Property(
            schema: new OA\Schema(
                description: 'Subcamp code of the participant, of the leader for a troop participant, null when none.',
            ),
            required: true,
        )]
        public ?string $subcamp,
    ) {
    }
}
