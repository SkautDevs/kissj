<?php

declare(strict_types=1);

namespace kissj\Programme\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ProgrammeApiPlaceDTO
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(description: 'Place identifier.'))]
        public int $id,
        #[OA\Property(schema: new OA\Schema(description: 'Place name, unique within the event.'))]
        public string $name,
        #[OA\Property(
            schema: new OA\Schema(description: 'WGS84 latitude, null exactly when lng is null.'),
            required: true,
        )]
        public ?float $lat,
        #[OA\Property(
            schema: new OA\Schema(description: 'WGS84 longitude, null exactly when lat is null.'),
            required: true,
        )]
        public ?float $lng,
    ) {
    }
}
