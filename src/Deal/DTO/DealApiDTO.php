<?php

declare(strict_types=1);

namespace kissj\Deal\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class DealApiDTO
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(description: 'Slug of the deal: sfh is the Safe From Harm training.'))]
        public string $slug,
        #[OA\Property(schema: new OA\Schema(description: 'Readable name of the event of the participant.'))]
        public string $eventName,
        #[OA\Property(schema: new OA\Schema(
            description: 'Nickname of the participant, else the first name, else the first and last name. Empty'
                . ' when nothing is filled in.',
        ))]
        public string $name,
        #[OA\Property(schema: new OA\Schema(description: 'True when the deal is done.'))]
        public bool $isDone,
    ) {
    }
}
