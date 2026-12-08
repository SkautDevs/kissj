<?php

declare(strict_types=1);

namespace kissj\Programme\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ProgrammeApiImageDTO
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(description: 'Absolute URL of the full image.', format: 'uri'))]
        public string $url,
        #[OA\Property(schema: new OA\Schema(description: 'Absolute URL of the thumbnail.', format: 'uri'))]
        public string $thumbUrl,
        #[OA\Property(schema: new OA\Schema(description: 'Alternative text of the image, may be empty.'))]
        public string $alt,
    ) {
    }
}
