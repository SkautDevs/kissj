<?php

declare(strict_types=1);

namespace kissj\Event\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class EventStatsCapacityDTO
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(
            description: 'Number of closed, approved and paid participants of the role group. Under total: of all'
                . ' roles, without troop participants who are not in a troop.',
        ))]
        public int $used,
        #[OA\Property(schema: new OA\Schema(
            description: 'Sum of the role maximums of the role group, null when a role has no maximum or the capacity'
                . ' is counted per contingent. Under total: the maximum of closed participants of the event, null'
                . ' when not set.',
        ), required: true)]
        public ?int $max,
    ) {
    }
}
