<?php

declare(strict_types=1);

namespace kissj\Order;

use kissj\Programme\ProgrammeEnrolment;

readonly class OrderLineData
{
    public function __construct(
        public string $name,
        public Price $price,
        public ?ProgrammeEnrolment $enrolment,
    ) {
    }
}
