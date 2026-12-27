<?php

declare(strict_types=1);

namespace kissj\Programme;

use kissj\Order\ReleasedOrder;

readonly class FreedEnrolments
{
    /**
     * @param list<ReleasedOrder> $releasedOrders
     */
    public function __construct(
        public int $enrolmentCount,
        public array $releasedOrders,
    ) {
    }
}
