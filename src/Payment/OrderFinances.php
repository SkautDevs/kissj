<?php

declare(strict_types=1);

namespace kissj\Payment;

readonly class OrderFinances
{
    /**
     * @param array<string, float> $paidTotal
     * @param array<string, float> $waitingTotal
     */
    public function __construct(
        public int $paidCount,
        public int $waitingCount,
        public array $paidTotal,
        public array $waitingTotal,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->paidCount === 0 && $this->waitingCount === 0;
    }

    /**
     * @return list<string>
     */
    public function getCurrencies(): array
    {
        $currencies = array_keys($this->paidTotal + $this->waitingTotal);
        sort($currencies);

        return $currencies;
    }
}
