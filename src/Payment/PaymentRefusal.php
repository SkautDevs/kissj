<?php

declare(strict_types=1);

namespace kissj\Payment;

use kissj\Authorization\RefusalReason;
use kissj\FlashMessages\MessageSeverity;

enum PaymentRefusal: string implements RefusalReason
{
    case AlreadyPaid = 'alreadyPaid';
    case AlreadyCancelled = 'alreadyCancelled';
    case NotWaiting = 'notWaiting';

    public function code(): string
    {
        return $this->value;
    }

    public function translationKey(): string
    {
        return match ($this) {
            self::AlreadyPaid => 'flash.warning.paymentAlreadyPaid',
            self::AlreadyCancelled => 'flash.warning.paymentAlreadyCanceled',
            self::NotWaiting => 'flash.warning.paymentNotWaiting',
        };
    }

    public function severity(): MessageSeverity
    {
        return MessageSeverity::Warning;
    }

    public function httpStatus(): int
    {
        return 409;
    }
}
