<?php

namespace kissj\ParticipantVendor;

use OpenApi\Spec as OA;

#[OA\Schema]
class VendoredParticipantType
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(
            description: 'Role code such as pl or ist, norole when the participant has none.',
        ), required: true)]
        public ?string $role,
        #[OA\Property(schema: new OA\Schema(description: 'First name.'), required: true)]
        public ?string $name,
        #[OA\Property(schema: new OA\Schema(description: 'Last name.'), required: true)]
        public ?string $surname,
        #[OA\Property(schema: new OA\Schema(description: 'Birth date as Y-m-d.'), required: true)]
        public ?string $birthdate,
        #[OA\Property(schema: new OA\Schema(description: 'Nickname, null when not set.'), required: true)]
        public ?string $nickname = null,
        #[OA\Property(schema: new OA\Schema(
            description: 'Full name of the troop leader, null for participants outside a troop.',
        ), required: true)]
        public ?string $leaderName = null,
        #[OA\Property(schema: new OA\Schema(description: 'Always null.'), required: true)]
        public ?string $leaderSurname = null,
        #[OA\Property(schema: new OA\Schema(
            description: 'Phone number of the troop leader, null for participants outside a troop.',
        ), required: true)]
        public ?string $leaderContact = null,
        #[OA\Property(schema: new OA\Schema(
            description: 'Psychical health problems, null without the health key.',
        ), required: true)]
        public ?string $psychicalHealth = null,
        #[OA\Property(schema: new OA\Schema(
            description: 'Physical health problems, null without the health key.',
        ), required: true)]
        public ?string $physicalHealth = null,
        #[OA\Property(schema: new OA\Schema(
            description: 'Medicaments taken, null without the health key.',
        ), required: true)]
        public ?string $medicaments = null,
    ) {
    }
}
