<?php

declare(strict_types=1);

namespace kissj\Event\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class EventStatsEventDTO
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(description: 'Human readable name of the event.'))]
        public string $name,
    ) {
    }
}
