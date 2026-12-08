<?php

declare(strict_types=1);

namespace kissj\Event\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class EventStatsDTO
{
    /**
     * @param array<string, EventStatsCapacityDTO> $capacity
     */
    public function __construct(
        #[OA\Property]
        public EventStatsEventDTO $event,
        #[OA\Property(schema: new OA\Schema(
            description: 'Capacity by key: total, plus one key per role group enabled for the event.',
        ))]
        public array $capacity,
        #[OA\Property(schema: new OA\Schema(description: 'Number of participants that have entered the event.'))]
        public int $entered,
        #[OA\Property(schema: new OA\Schema(
            description: 'Time the statistics were computed as an ISO 8601 (Atom) timestamp.',
            format: 'date-time',
        ))]
        public string $generatedAt,
    ) {
    }
}
