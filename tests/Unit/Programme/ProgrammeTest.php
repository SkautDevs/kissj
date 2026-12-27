<?php

declare(strict_types=1);

namespace Tests\Unit\Programme;

use kissj\Application\DateTimeUtils;
use kissj\Participant\ParticipantRole;
use kissj\Programme\Programme;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ProgrammeTest extends TestCase
{
    #[DataProvider('overlapProvider')]
    public function testOverlap(string $startA, string $endA, string $startB, string $endB, bool $expected): void
    {
        $a = $this->createProgramme($startA, $endA);
        $b = $this->createProgramme($startB, $endB);

        // overlapsWith is symmetric, so both directions must agree
        self::assertSame($expected, $a->overlapsWith($b));
        self::assertSame($expected, $b->overlapsWith($a));
    }

    /**
     * @return array<string, array{string, string, string, string, bool}>
     */
    public static function overlapProvider(): array
    {
        return [
            'touching borders do not overlap' =>
                ['2027-06-05 08:00', '2027-06-05 10:00', '2027-06-05 10:00', '2027-06-05 12:00', false],
            'partial overlap' =>
                ['2027-06-05 08:00', '2027-06-05 10:01', '2027-06-05 10:00', '2027-06-05 12:00', true],
            'containment overlaps' =>
                ['2027-06-05 00:00', '2027-06-06 00:00', '2027-06-05 10:00', '2027-06-05 12:00', true],
        ];
    }

    public function testAProgrammeHasStartedFromItsStartOn(): void
    {
        $programme = $this->createProgramme('2027-06-05 08:00', '2027-06-05 10:00');

        self::assertFalse($programme->hasStarted(DateTimeUtils::getDateTime('2027-06-05 07:59:59')));
        self::assertTrue($programme->hasStarted(DateTimeUtils::getDateTime('2027-06-05 08:00:00')));
        self::assertTrue($programme->hasStarted(DateTimeUtils::getDateTime('2027-06-05 08:00:01')));
    }

    #[DataProvider('openProvider')]
    public function testIsOpen(?int $capacity, bool $isAutoenrolled, bool $expected): void
    {
        $programme = new Programme();
        $programme->capacity = $capacity;
        $programme->isAutoenrolled = $isAutoenrolled;

        self::assertSame($expected, $programme->isOpen());
    }

    /**
     * @return array<string, array{int|null, bool, bool}>
     */
    public static function openProvider(): array
    {
        return [
            'without capacity' => [null, false, true],
            'with capacity' => [5, false, false],
            'autoenrolled without capacity' => [null, true, false],
            'autoenrolled with capacity' => [5, true, false],
        ];
    }

    public function testRolesAreStoredCommaWrappedAndReadBackInOrder(): void
    {
        $programme = new Programme();
        $programme->roles = [ParticipantRole::Ist, ParticipantRole::Guest];

        self::assertSame(',ist,guest,', $programme->getRowData()['roles']);
        self::assertSame([ParticipantRole::Ist, ParticipantRole::Guest], $programme->roles);
    }

    public function testNoRolesAreStoredAsEmptyString(): void
    {
        $programme = new Programme();
        $programme->roles = [];

        self::assertSame('', $programme->getRowData()['roles']);
        self::assertSame([], $programme->roles);
    }

    public function testIsForRoleMatchesOnlyListedRoles(): void
    {
        $programme = new Programme();
        $programme->roles = [ParticipantRole::Ist];

        self::assertTrue($programme->isForRole(ParticipantRole::Ist));
        self::assertFalse($programme->isForRole(ParticipantRole::Guest));
    }

    public function testSubcampsAreStoredCommaWrappedAndReadBackInOrder(): void
    {
        $programme = new Programme();
        $programme->subcamps = ['orange', 'green'];

        self::assertSame(',orange,green,', $programme->getRowData()['subcamps']);
        self::assertSame(['orange', 'green'], $programme->subcamps);
    }

    public function testNoSubcampsAreStoredAsEmptyString(): void
    {
        $programme = new Programme();
        $programme->subcamps = [];

        self::assertSame('', $programme->getRowData()['subcamps']);
        self::assertSame([], $programme->subcamps);
    }

    public function testIsForSubcampWithoutLimitAcceptsEveryoneIncludingNull(): void
    {
        $programme = new Programme();
        $programme->subcamps = [];

        self::assertTrue($programme->isForSubcamp('white'));
        self::assertTrue($programme->isForSubcamp(null));
    }

    public function testIsForSubcampWithLimit(): void
    {
        $programme = new Programme();
        $programme->subcamps = ['orange', 'green'];

        self::assertTrue($programme->isForSubcamp('green'));
        self::assertFalse($programme->isForSubcamp('white'));
        self::assertFalse($programme->isForSubcamp(null));
    }

    public function testPricesAreStoredAsJsonAndReadBack(): void
    {
        $programme = new Programme();
        $programme->prices = ['pl' => 200, 'pp' => 100];

        self::assertSame('{"pl":200,"pp":100}', $programme->getRowData()['prices']);
        self::assertSame(['pl' => 200, 'pp' => 100], $programme->prices);
    }

    public function testNoPricesAreStoredAsEmptyString(): void
    {
        $programme = new Programme();
        $programme->prices = [];

        self::assertSame('', $programme->getRowData()['prices']);
        self::assertSame([], $programme->prices);
    }

    private function createProgramme(string $start, string $end): Programme
    {
        $programme = new Programme();
        $programme->start = DateTimeUtils::getDateTime($start);
        $programme->end = DateTimeUtils::getDateTime($end);

        return $programme;
    }
}
