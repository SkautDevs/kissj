<?php

declare(strict_types=1);

namespace kissj\Programme\DTO;

use kissj\Participant\ParticipantRole;
use kissj\User\UserStatus;
use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ProgrammeApiParticipantDTO
{
    /**
     * @param list<ProgrammeApiDealDTO> $deals
     */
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
        #[OA\Property(schema: new OA\Schema(
            description: 'Status of the registration, of the leader for a patrol or technical team member.',
            enum: [
                UserStatus::Open->value,
                UserStatus::Closed->value,
                UserStatus::Approved->value,
                UserStatus::Paid->value,
            ],
        ))]
        public string $status,
        #[OA\Property(
            schema: new OA\Schema(
                description: 'Personal code of the participant, null when their dashboard does not show it. For display'
                    . ' to the participant only.',
            ),
            required: true,
        )]
        public ?string $personalCode,
        #[OA\Property(
            schema: new OA\Schema(
                description: 'Content of the entry QR code, null until the participant is paid and at an event that'
                    . ' does not hand the QR code out. A secret: whoever holds it enters as the participant.',
            ),
            required: true,
        )]
        public ?string $entryCode,
        #[OA\Property(
            schema: new OA\Schema(
                description: 'Troop or patrol of the participant, null when it has none or the group has no name.',
            ),
            required: true,
        )]
        public ?ProgrammeApiGroupDTO $group,
        #[OA\Property(schema: new OA\Schema(
            description: 'Deals the dashboard offers to the participant, in its order.',
        ))]
        public array $deals,
    ) {
    }
}
