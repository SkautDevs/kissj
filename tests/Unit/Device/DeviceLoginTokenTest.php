<?php

declare(strict_types=1);

namespace Tests\Unit\Device;

use kissj\Application\DateTimeUtils;
use kissj\Device\DeviceLoginToken;
use PHPUnit\Framework\TestCase;

class DeviceLoginTokenTest extends TestCase
{
    public function testIsUsableUntilTheMomentOfExpiry(): void
    {
        $expiresAt = DateTimeUtils::getDateTime('2027-01-10 12:05:00');
        $loginToken = new DeviceLoginToken();
        $loginToken->usedAt = null;
        $loginToken->expiresAt = $expiresAt;

        self::assertTrue($loginToken->isUsable($expiresAt->modify('-1 second')));
        self::assertFalse($loginToken->isUsable($expiresAt));
    }
}
