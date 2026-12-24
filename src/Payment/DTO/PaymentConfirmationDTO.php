<?php

declare(strict_types=1);

namespace kissj\Payment\DTO;

readonly class PaymentConfirmationDTO
{
    /**
     * @param list<string> $notices
     */
    public function __construct(
        public array $notices,
    ) {
    }
}
