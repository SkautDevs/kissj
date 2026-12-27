<?php

declare(strict_types=1);

namespace kissj\Order;

readonly class ReleasedOrder
{
    public function __construct(
        public ParticipantOrder $order,
        public OrderStatus $statusBefore,
    ) {
    }
}
