<?php

declare(strict_types=1);

namespace Tests\Unit\Programme;

use kissj\Programme\ProgrammeEnrolmentRefusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

class ProgrammeEnrolmentRefusalTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string, int}>
     */
    public static function reasonProvider(): iterable
    {
        yield 'notPaid' => ['notPaid', 'flash.warning.programmeNotPaid', 'warning', 400];
        yield 'closed' => ['closed', 'flash.warning.programmeEnrolmentClosed', 'warning', 400];
        yield 'notFound' => ['notFound', 'flash.error.programmeNotFound', 'error', 400];
        yield 'notPossible' => ['notPossible', 'flash.warning.programmeNotPossible', 'warning', 400];
        yield 'started' => ['started', 'flash.warning.programmeStarted', 'warning', 400];
        yield 'wrongRole' => ['wrongRole', 'flash.warning.programmeWrongRole', 'warning', 400];
        yield 'wrongSubcamp' => ['wrongSubcamp', 'flash.warning.programmeWrongSubcamp', 'warning', 400];
        yield 'alreadyEnrolled' => ['alreadyEnrolled', 'flash.warning.programmeAlreadyEnrolled', 'warning', 400];
        yield 'notEnrolled' => ['notEnrolled', 'flash.warning.programmeNotEnrolled', 'warning', 400];
        yield 'conflict' => ['conflict', 'flash.warning.programmeConflict', 'warning', 400];
        yield 'full' => ['full', 'flash.warning.programmeFull', 'warning', 400];
        yield 'priceNotConfirmed' => [
            'priceNotConfirmed',
            'flash.warning.programmePriceNotConfirmed',
            'warning',
            400,
        ];
        yield 'paidLocked' => ['paidLocked', 'flash.warning.programmePaidLocked', 'warning', 400];
        yield 'autoenrolledNoAssign' => [
            'autoenrolledNoAssign',
            'flash.warning.programmeAutoenrolledNoAssign',
            'warning',
            409,
        ];
        yield 'cancelledNoAssign' => ['cancelledNoAssign', 'flash.warning.programmeCancelledNoAssign', 'warning', 409];
        yield 'alreadyAssigned' => ['alreadyAssigned', 'flash.warning.programmeAlreadyAssigned', 'warning', 409];
        yield 'notAssigned' => ['notAssigned', 'flash.warning.programmeNotAssigned', 'warning', 409];
    }

    #[DataProvider('reasonProvider')]
    public function testReasonGivesItsKeySeverityAndStatus(
        string $code,
        string $translationKey,
        string $severity,
        int $httpStatus,
    ): void {
        $reason = ProgrammeEnrolmentRefusal::from($code);

        self::assertSame($code, $reason->code());
        self::assertSame($translationKey, $reason->translationKey());
        self::assertSame($severity, $reason->severity()->value);
        self::assertSame($httpStatus, $reason->httpStatus());
    }

    public function testEveryReasonIsListed(): void
    {
        self::assertCount(17, ProgrammeEnrolmentRefusal::cases());
    }

    #[DataProvider('localeProvider')]
    public function testEveryReasonKeyExistsInTheCatalogue(string $locale): void
    {
        $catalogue = Yaml::parseFile(__DIR__ . '/../../../src/Templates/' . $locale . '.yaml');

        $missing = array_filter(
            array_map(
                static fn (ProgrammeEnrolmentRefusal $reason): string => $reason->translationKey(),
                ProgrammeEnrolmentRefusal::cases(),
            ),
            static function (string $key) use ($catalogue): bool {
                $node = $catalogue;
                foreach (explode('.', $key) as $segment) {
                    if (is_array($node) === false || array_key_exists($segment, $node) === false) {
                        return true;
                    }
                    $node = $node[$segment];
                }

                return is_string($node) === false;
            },
        );

        self::assertSame([], array_values($missing), 'Keys missing in ' . $locale . '.yaml');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function localeProvider(): iterable
    {
        yield 'cs' => ['cs'];
        yield 'en' => ['en'];
        yield 'sk' => ['sk'];
    }
}
