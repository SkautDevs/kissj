<?php

declare(strict_types=1);

namespace kissj\Programme\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ProgrammeApiSectionDTO
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(description: 'Section identifier.'))]
        public int $id,
        #[OA\Property(schema: new OA\Schema(description: 'Section name.'))]
        public string $name,
        #[OA\Property(
            schema: new OA\Schema(description: 'Longer text about the section, null when none is set.'),
            required: true,
        )]
        public ?string $description,
        #[OA\Property(schema: new OA\Schema(
            description: 'True when a programme of the section cannot be held together with an overlapping programme'
                . ' of this or any other exclusive section.',
        ))]
        public bool $isExclusive,
    ) {
    }
}
