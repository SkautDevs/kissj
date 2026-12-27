<?php

declare(strict_types=1);

namespace kissj\Programme\DTO;

use kissj\Participant\ParticipantRole;
use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ProgrammeApiProgrammeDTO
{
    /**
     * @param list<string> $targetRoles
     * @param list<string> $targetSubcamps
     * @param list<ProgrammeApiImageDTO> $images
     */
    public function __construct(
        #[OA\Property(schema: new OA\Schema(description: 'Programme identifier.'))]
        public int $id,
        #[OA\Property(schema: new OA\Schema(description: 'Programme title, plain text.'))]
        public string $name,
        #[OA\Property(schema: new OA\Schema(description: 'Identifier of the section the programme belongs to.'))]
        public int $sectionId,
        #[OA\Property(schema: new OA\Schema(
            description: 'Programme description, plain text where line breaks are meaningful, may be empty.',
        ))]
        public string $description,
        #[OA\Property(schema: new OA\Schema(
            description: 'Name of the place of the programme, an empty string when it has none.',
        ))]
        public string $place,
        #[OA\Property(
            schema: new OA\Schema(description: 'Identifier of the place of the programme, null when it has none.'),
            required: true,
        )]
        public ?int $placeId,
        #[OA\Property(schema: new OA\Schema(
            description: 'Start of the programme as an ISO 8601 (Atom) timestamp.',
            format: 'date-time',
        ))]
        public string $start,
        #[OA\Property(schema: new OA\Schema(
            description: 'End of the programme as an ISO 8601 (Atom) timestamp.',
            format: 'date-time',
        ))]
        public string $end,
        #[OA\Property(schema: new OA\Schema(
            description: 'True when the programme is fixed for every participant of its roles and subcamps and nobody'
                . ' enrols in it.',
        ))]
        public bool $isAutoenrolled,
        #[OA\Property(schema: new OA\Schema(
            description: 'True when the programme has no capacity: anyone can come. A participant can add it to'
                . ' their programmes, which holds no place and is in no conflict.'
                . ' False for an autoenrolled programme.',
        ))]
        public bool $isOpen,
        #[OA\Property(schema: new OA\Schema(
            description: 'True when the programme costs money for at least one role it is meant for. What it costs one'
                . ' participant is only in the offers of that participant.',
        ))]
        public bool $isPaid,
        #[OA\Property(schema: new OA\Schema(
            description: 'Participant roles the programme is meant for.',
            items: new OA\Schema(type: 'string', enum: [ParticipantRole::class]),
        ))]
        public array $targetRoles,
        #[OA\Property(schema: new OA\Schema(
            description: 'Subcamp codes the programme is meant for, empty when it is meant for every subcamp.',
        ))]
        public array $targetSubcamps,
        #[OA\Property(schema: new OA\Schema(description: 'Images of the programme in display order.'))]
        public array $images,
    ) {
    }
}
