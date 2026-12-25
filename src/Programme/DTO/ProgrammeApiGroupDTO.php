<?php

declare(strict_types=1);

namespace kissj\Programme\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ProgrammeApiGroupDTO
{
    public const string KIND_TROOP = 'troop';
    public const string KIND_PATROL = 'patrol';

    public function __construct(
        #[OA\Property(schema: new OA\Schema(
            description: 'Kind of the group.',
            enum: [self::KIND_TROOP, self::KIND_PATROL],
        ))]
        public string $kind,
        #[OA\Property(schema: new OA\Schema(description: 'Name of the group, never empty.'))]
        public string $name,
        #[OA\Property(
            schema: new OA\Schema(
                description: 'Full name of the leader of the group, null when the participant is the leader.',
            ),
            required: true,
        )]
        public ?string $leaderName,
        #[OA\Property(
            schema: new OA\Schema(
                description: 'Phone number of the leader of the group, null when the participant is the leader or the'
                    . ' leader gave none.',
            ),
            required: true,
        )]
        public ?string $leaderPhone,
    ) {
    }
}
