<?php

declare(strict_types=1);

namespace kissj\Application;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class HealthStatusDTO
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(description: 'Either ok or error.', example: 'ok'))]
        public string $status,
    ) {
    }
}
