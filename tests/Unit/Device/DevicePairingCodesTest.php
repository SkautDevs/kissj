<?php

declare(strict_types=1);

namespace Tests\Unit\Device;

use kissj\Device\DevicePairingCodes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DevicePairingCodesTest extends TestCase
{
    public function testUserCodeIsSixDigits(): void
    {
        for ($i = 0; $i < 20; $i++) {
            self::assertMatchesRegularExpression('/^\d{6}$/', DevicePairingCodes::generateUserCode());
        }
    }

    public function testDeviceCodeIs32Hex(): void
    {
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', DevicePairingCodes::generateDeviceCode());
    }

    public function testSessionTokenIs64Hex(): void
    {
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', DevicePairingCodes::generateSessionToken());
    }

    public function testTwoDrawsDiffer(): void
    {
        self::assertNotSame(DevicePairingCodes::generateDeviceCode(), DevicePairingCodes::generateDeviceCode());
        self::assertNotSame(DevicePairingCodes::generateSessionToken(), DevicePairingCodes::generateSessionToken());
    }

    public function testNormaliseStripsSpacesAndDashesOnly(): void
    {
        self::assertSame('483291', DevicePairingCodes::normaliseUserCode('483-291'));
        self::assertSame('483291', DevicePairingCodes::normaliseUserCode(' 483 291 '));
        self::assertSame('48a291', DevicePairingCodes::normaliseUserCode('48a291'));
    }

    #[DataProvider('provideWellFormedCodes')]
    public function testFromAddress(string $value, string $expected): void
    {
        self::assertSame($expected, DevicePairingCodes::fromAddress($value));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideWellFormedCodes(): iterable
    {
        yield 'six digits' => ['483291', '483291'];
        yield 'with a space' => ['483 291', '483291'];
        yield 'with a dash' => ['483-291', '483291'];
        yield 'with leading zeros' => ['000291', '000291'];
    }

    #[DataProvider('provideMalformedCodes')]
    public function testFromAddressIsNullForAMalformedCode(mixed $value): void
    {
        self::assertNull(DevicePairingCodes::fromAddress($value));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideMalformedCodes(): iterable
    {
        yield 'five digits' => ['48329'];
        yield 'seven digits' => ['4832910'];
        yield 'a letter' => ['48329a'];
        yield 'a trailing line break' => ["483291\n"];
        yield 'empty' => [''];
        yield 'markup' => ['<b>483291</b>'];
        yield 'an array' => [['483291']];
        yield 'missing' => [null];
        yield 'an int' => [483291];
    }
}
