<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Fixture\UndocumentedProperty;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class UndocumentedPropertyDTO
{
    public function __construct(
        #[OA\Property]
        public string $documented,
        public string $missing,
    ) {
    }
}
