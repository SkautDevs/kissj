<?php

declare(strict_types=1);

namespace Tests\Unit\Device;

use kissj\Device\DevicePairingRefusal;
use PHPUnit\Framework\TestCase;

class DevicePairingRefusalTest extends TestCase
{
    public function testEachRefusalHasItsCodeKeyStatusAndSeverity(): void
    {
        $expected = [
            [
                DevicePairingRefusal::TooManyAttempts,
                'tooManyAttempts',
                'flash.warning.devicePairingTooManyAttempts',
                429,
            ],
            [DevicePairingRefusal::InvalidCode, 'invalidCode', 'flash.warning.devicePairingCodeInvalid', 400],
            [DevicePairingRefusal::CodeAlreadyUsed, 'codeAlreadyUsed', 'flash.warning.devicePairingCodeUsed', 409],
        ];

        foreach ($expected as [$reason, $code, $key, $status]) {
            self::assertSame($code, $reason->code());
            self::assertSame($key, $reason->translationKey());
            self::assertSame($status, $reason->httpStatus());
            self::assertSame('warning', $reason->severity()->value);
        }
    }
}
