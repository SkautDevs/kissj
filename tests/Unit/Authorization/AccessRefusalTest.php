<?php

declare(strict_types=1);

namespace Tests\Unit\Authorization;

use kissj\Authorization\AccessRefusal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

class AccessRefusalTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string, int}>
     */
    public static function reasonProvider(): iterable
    {
        yield 'notLogged' => ['notLogged', 'flash.warning.notLogged', 'warning', 401];
        yield 'wrongEvent' => ['wrongEvent', 'flash.warning.wrongEvent', 'warning', 401];
        yield 'adminOnly' => ['adminOnly', 'flash.error.adminOnly', 'error', 403];
        yield 'programmeAdminOnly' => ['programmeAdminOnly', 'flash.error.programmeAdminOnly', 'error', 403];
        yield 'patrolLeaderOnly' => ['patrolLeaderOnly', 'flash.error.plOnly', 'error', 403];
        yield 'troopLeaderOnly' => ['troopLeaderOnly', 'flash.error.tlOnly', 'error', 403];
        yield 'troopParticipantOnly' => ['troopParticipantOnly', 'flash.error.tpOnly', 'error', 403];
        yield 'technicalTeamLeaderOnly' => ['technicalTeamLeaderOnly', 'flash.error.ttlOnly', 'error', 403];
        yield 'wrongPatrol' => ['wrongPatrol', 'flash.error.wrongPatrol', 'error', 403];
        yield 'wrongTroop' => ['wrongTroop', 'flash.error.wrongTroop', 'error', 403];
        yield 'wrongTechnicalTeam' => ['wrongTechnicalTeam', 'flash.error.wrongTechnicalTeam', 'error', 403];
        yield 'notLeader' => ['notLeader', 'flash.error.notLeader', 'error', 403];
        yield 'badgesNotAllowed' => ['badgesNotAllowed', 'flash.error.badgesNotAllowed', 'error', 403];
        yield 'subcampAssignmentNotAllowed' => [
            'subcampAssignmentNotAllowed',
            'flash.error.subcampAssignmentNotAllowed',
            'error',
            403,
        ];
        yield 'paidProgrammesNotAllowed' => [
            'paidProgrammesNotAllowed',
            'flash.error.paidProgrammesNotAllowed',
            'error',
            403,
        ];
        yield 'ownerTransferNotAllowed' => [
            'ownerTransferNotAllowed',
            'flash.error.ownerTransferNotAllowed',
            'error',
            403,
        ];
        yield 'foodStatsNotAllowed' => ['foodStatsNotAllowed', 'flash.warning.foodStatsNotAllowed', 'warning', 403];
        yield 'openStatusRequired' => ['openStatusRequired', 'flash.error.openStatusRequired', 'error', 409];
        yield 'lockedStatusRequired' => ['lockedStatusRequired', 'flash.error.lockedStatusRequired', 'error', 409];
        yield 'paidStatusRequired' => ['paidStatusRequired', 'flash.error.paidStatusRequired', 'error', 409];
        yield 'paidOrCancelledStatusRequired' => [
            'paidOrCancelledStatusRequired',
            'flash.error.paidOrCancelledStatusRequired',
            'error',
            409,
        ];
        yield 'ownerTransferAfterEventStart' => [
            'ownerTransferAfterEventStart',
            'flash.error.ownerTransferAfterEventStart',
            'warning',
            409,
        ];
        yield 'loggedIn' => ['loggedIn', 'flash.warning.loggedIn', 'warning', 409];
        yield 'roleChoosed' => ['roleChoosed', 'flash.warning.roleChoosed', 'warning', 409];
        yield 'chooseRoleNeeded' => ['chooseRoleNeeded', 'flash.info.chooseRoleNeeded', 'info', 409];
        yield 'fileNotFound' => ['fileNotFound', 'flash.error.fileNotFound', 'error', 404];
        yield 'crossSiteRequest' => ['crossSiteRequest', 'flash.error.crossSiteRequest', 'error', 403];
    }

    #[DataProvider('reasonProvider')]
    public function testReasonGivesItsKeySeverityAndStatus(
        string $code,
        string $translationKey,
        string $severity,
        int $httpStatus,
    ): void {
        $reason = AccessRefusal::from($code);

        self::assertSame($code, $reason->code());
        self::assertSame($translationKey, $reason->translationKey());
        self::assertSame($severity, $reason->severity()->value);
        self::assertSame($httpStatus, $reason->httpStatus());
    }

    public function testEveryReasonIsListed(): void
    {
        self::assertCount(27, AccessRefusal::cases());
    }

    #[DataProvider('localeProvider')]
    public function testEveryReasonKeyExistsInTheCatalogue(string $locale): void
    {
        $catalogue = Yaml::parseFile(__DIR__ . '/../../../src/Templates/' . $locale . '.yaml');

        $missing = array_filter(
            array_map(static fn (AccessRefusal $reason): string => $reason->translationKey(), AccessRefusal::cases()),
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
