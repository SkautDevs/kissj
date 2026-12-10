<?php

declare(strict_types=1);

namespace kissj\Payment;

use kissj\FlashMessages\MessageSeverity;

readonly class PaymentResultMessage
{
    /**
     * @param array<string, string> $translationParams
     */
    public function __construct(
        public MessageSeverity $severity,
        public string $translationKey,
        public array $translationParams = [],
    ) {
    }
}
