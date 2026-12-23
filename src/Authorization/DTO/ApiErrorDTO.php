<?php

declare(strict_types=1);

namespace kissj\Authorization\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ApiErrorDTO
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(description: 'Code of the refusal. Each operation lists its codes.'))]
        public string $error,
        #[OA\Property(schema: new OA\Schema(
            description: 'The refusal as a text for a person, in the language of the request.',
        ))]
        public string $message,
    ) {
    }
}
