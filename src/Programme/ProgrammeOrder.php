<?php

declare(strict_types=1);

namespace kissj\Programme;

use kissj\Order\ParticipantOrder;

readonly class ProgrammeOrder
{
    public function __construct(
        public int $programmeId,
        public ParticipantOrder $order,
    ) {
    }
}
