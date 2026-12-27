<?php

declare(strict_types=1);

namespace Tests\Unit\Order;

use kissj\Application\DateTimeUtils;
use kissj\Order\OrderStatus;
use kissj\Payment\PaymentStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OrderStatusTest extends TestCase
{
    #[DataProvider('statusProvider')]
    public function testStatusIsDerived(
        string $expected,
        string $paymentStatus,
        bool $isCancelled,
        bool $isExpired,
        bool $isRefunded,
    ): void {
        $now = DateTimeUtils::getDateTime('2027-06-01 12:00');

        self::assertSame($expected, OrderStatus::derive(
            PaymentStatus::from($paymentStatus),
            $isCancelled ? $now : null,
            $isExpired ? $now : null,
            $isRefunded ? $now : null,
        )->value);
    }

    /**
     * @return array<string, array{string, string, bool, bool, bool}>
     */
    public static function statusProvider(): array
    {
        return [
            'nothing happened yet' => ['waiting', 'waiting', false, false, false],
            'payment came' => ['paid', 'paid', false, false, false],
            'admin cancelled only the payment' => ['waived', 'canceled', false, false, false],
            'released before it was paid' => ['cancelled', 'canceled', true, false, false],
            'released after it was paid' => ['toRefund', 'paid', true, false, false],
            'not paid in time' => ['expired', 'canceled', false, true, false],
            'money sent back' => ['refunded', 'paid', true, false, true],
            'refund wins over expiry' => ['refunded', 'paid', true, true, true],
            'expiry wins over release' => ['expired', 'canceled', true, true, false],
        ];
    }
}
