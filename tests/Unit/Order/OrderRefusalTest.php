<?php

declare(strict_types=1);

namespace Tests\Unit\Order;

use kissj\Order\OrderRefusal;
use PHPUnit\Framework\TestCase;

class OrderRefusalTest extends TestCase
{
    public function testReasonGivesItsKeySeverityAndStatus(): void
    {
        $reason = OrderRefusal::from('notToRefund');

        self::assertSame('notToRefund', $reason->code());
        self::assertSame('flash.warning.orderNotToRefund', $reason->translationKey());
        self::assertSame('warning', $reason->severity()->value);
        self::assertSame(409, $reason->httpStatus());
    }
}
