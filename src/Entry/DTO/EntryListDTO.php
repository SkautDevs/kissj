<?php

declare(strict_types=1);

namespace kissj\Entry\DTO;

use kissj\Entry\EntryParticipant;
use OpenApi\Spec as OA;

#[OA\Schema]
readonly class EntryListDTO
{
    /**
     * @param array<string, array<EntryParticipant>> $roles
     */
    public function __construct(
        #[OA\Property(schema: new OA\Schema(description: 'Human readable name of the event.'))]
        public string $eventName,
        #[OA\Property(schema: new OA\Schema(description: 'URL slug of the event.'))]
        public string $eventSlug,
        #[OA\Property(schema: new OA\Schema(
            description: 'Participants keyed by role then by identifier, an empty array when there are none.',
            anyOf: [
                new OA\Schema(
                    type: 'object',
                    additionalProperties: new OA\Schema(
                        type: 'object',
                        additionalProperties: new OA\Schema(ref: EntryParticipant::class),
                        minProperties: 1,
                    ),
                    propertyNames: new OA\Schema(enum: ['pl', 'tl', 'ist', 'guest', 'ot', 'ttl']),
                ),
                new OA\Schema(type: 'array', items: new OA\Schema(), maxItems: 0),
            ],
        ))]
        public array $roles,
    ) {
    }
}
