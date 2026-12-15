<?php

declare(strict_types=1);

namespace kissj\Entry;

use OpenApi\Spec as OA;

#[OA\Schema]
class EntryParticipant
{
    /** @var EntryParticipant[] */
    #[OA\Property(schema: new OA\Schema(
        description: 'Group members keyed by identifier, an empty array when the participant leads no group.',
        anyOf: [
            new OA\Schema(type: 'object', additionalProperties: new OA\Schema(ref: EntryParticipant::class)),
            new OA\Schema(type: 'array', items: new OA\Schema(), maxItems: 0),
        ],
    ), required: true)]
    public array $participants = [];

    public function __construct(
        #[OA\Property(schema: new OA\Schema(description: 'Participant identifier used by the entry and leave routes.'))]
        public readonly int $id,
        #[OA\Property(schema: new OA\Schema(description: 'First name, empty when not filled in.'))]
        public readonly string $firstname,
        #[OA\Property(schema: new OA\Schema(description: 'Last name, empty when not filled in.'))]
        public readonly string $lastname,
        #[OA\Property(schema: new OA\Schema(description: 'Nickname, empty when none is set.'))]
        public readonly string $nickname,
        #[OA\Property(schema: new OA\Schema(
            description: 'Name of the patrol the participant belongs to, empty when there is none.',
        ))]
        public readonly string $patrolName,
        #[OA\Property(schema: new OA\Schema(description: 'TIE code printed on the participant ticket.'))]
        public readonly string $tieCode,
        #[OA\Property(schema: new OA\Schema(
            description: 'Birth date as a serialized PHP DateTime, the current time when unknown.',
            type: 'object',
            properties: [
                new OA\Property(property: 'date', schema: new OA\Schema(
                    description: 'Local date and time as Y-m-d H:i:s.u, midnight for a known birth date.',
                    type: 'string',
                    example: '2008-05-17 00:00:00.000000',
                )),
                new OA\Property(property: 'timezone_type', schema: new OA\Schema(
                    description: '3 means timezone is a zone identifier.',
                    type: 'integer',
                )),
                new OA\Property(property: 'timezone', schema: new OA\Schema(
                    description: 'Timezone identifier of the date.',
                    type: 'string',
                )),
            ],
            required: ['date', 'timezone_type', 'timezone'],
        ))]
        public readonly \DateTimeInterface $birthDate,
        #[OA\Property(schema: new OA\Schema(
            description: 'valid when not entered yet, used when entered, left when the participant has left.',
        ))]
        public readonly EntryStatus $entryStatus,
        #[OA\Property(schema: new OA\Schema(description: 'True when the SFH deal of the participant is done.'))]
        public readonly bool $sfh,
        #[OA\Property(schema: new OA\Schema(
            description: 'True when the role of the participant requires the SFH deal at this event.',
        ))]
        public readonly bool $sfhRequired,
        #[OA\Property(schema: new OA\Schema(
            description: 'Translated t-shirt shape, null when the participant has no t-shirt.',
        ), required: true)]
        public readonly ?string $tshirtShape = null,
        #[OA\Property(schema: new OA\Schema(
            description: 'Translated t-shirt size, null when the participant has no t-shirt.',
        ), required: true)]
        public readonly ?string $tshirtSize = null,
    ) {
    }
}
