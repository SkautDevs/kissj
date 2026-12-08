<?php

declare(strict_types=1);

namespace kissj\Entry\DTO;

use kissj\Entry\EntryStatus;
use OpenApi\Spec as OA;

#[OA\Schema]
readonly class EntryErrorDTO
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(
            description: 'Status of a refused request.',
            type: 'string',
            enum: ['invalid'],
        ))]
        public EntryStatus $status,
        #[OA\Property(schema: new OA\Schema(
            description: 'English reason the request was refused, for humans and logs. The text can change, apps'
                . ' must check status.',
            examples: ['participant not found', 'invalid event secret', 'participant not paid'],
        ))]
        public string $reason,
    ) {
    }
}
