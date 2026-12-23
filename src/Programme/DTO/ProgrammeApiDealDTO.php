<?php

declare(strict_types=1);

namespace kissj\Programme\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ProgrammeApiDealDTO
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(description: 'Slug of the deal.'))]
        public string $slug,
        #[OA\Property(schema: new OA\Schema(
            description: 'Czech name of the deal, whatever the language of the request.',
        ))]
        public string $name,
        #[OA\Property(schema: new OA\Schema(description: 'True when the participant has finished the deal.'))]
        public bool $isDone,
        #[OA\Property(
            schema: new OA\Schema(
                description: 'Link of the participant that opens the deal, null when there is none. It carries the'
                    . ' token of the deal, so it is a secret: never log it.',
            ),
            required: true,
        )]
        public ?string $url,
    ) {
    }
}
