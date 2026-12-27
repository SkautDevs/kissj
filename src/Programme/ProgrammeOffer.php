<?php

declare(strict_types=1);

namespace kissj\Programme;

use DateTimeImmutable;
use kissj\Order\Price;

readonly class ProgrammeOffer
{
    public function __construct(
        public int $programmeId,
        public Price $price,
        public string $currency,
        public DateTimeImmutable $due,
    ) {
    }
}
