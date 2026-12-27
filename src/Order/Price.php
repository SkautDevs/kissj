<?php

declare(strict_types=1);

namespace kissj\Order;

readonly class Price
{
    public function __construct(
        public int $payerPrice,
        public int $memberPrice,
        public int $memberCount,
    ) {
    }

    public function getTotal(): int
    {
        return $this->payerPrice + $this->memberPrice * $this->memberCount;
    }

    public function isFree(): bool
    {
        return $this->getTotal() === 0;
    }
}
