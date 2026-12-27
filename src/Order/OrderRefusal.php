<?php

declare(strict_types=1);

namespace kissj\Order;

use kissj\Authorization\RefusalReason;
use kissj\FlashMessages\MessageSeverity;

enum OrderRefusal: string implements RefusalReason
{
    case NotToRefund = 'notToRefund';

    public function code(): string
    {
        return $this->value;
    }

    public function translationKey(): string
    {
        return match ($this) {
            self::NotToRefund => 'flash.warning.orderNotToRefund',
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
