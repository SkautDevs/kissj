<?php

declare(strict_types=1);

namespace kissj\Order;

use DateTimeInterface;
use kissj\Payment\PaymentStatus;

enum OrderStatus: string
{
    case Waiting = 'waiting';
    case Paid = 'paid';
    case Waived = 'waived';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
    case ToRefund = 'toRefund';
    case Refunded = 'refunded';

    public static function derive(
        PaymentStatus $paymentStatus,
        ?DateTimeInterface $cancelledAt,
        ?DateTimeInterface $expiredAt,
        ?DateTimeInterface $refundedAt,
    ): self {
        if ($refundedAt !== null) {
            return self::Refunded;
        }

        if ($expiredAt !== null) {
            return self::Expired;
        }

        if ($cancelledAt !== null) {
            return $paymentStatus === PaymentStatus::Paid ? self::ToRefund : self::Cancelled;
        }

        return match ($paymentStatus) {
            PaymentStatus::Waiting => self::Waiting,
            PaymentStatus::Paid => self::Paid,
            PaymentStatus::Canceled => self::Waived,
        };
    }
}
