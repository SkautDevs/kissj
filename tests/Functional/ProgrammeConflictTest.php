<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Application\DateTimeUtils;
use kissj\Event\EventRepository;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeSection;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AppTestCase;

class ProgrammeConflictTest extends AppTestCase
{
    #[DataProvider('conflictProvider')]
    public function testConflict(
        ?int $capacityB,
        bool $isAutoenrolledB,
        bool $areSectionsRequired,
        string $startB,
        bool $expected,
    ): void {
        $app = $this->getTestApp();
        $container = $app->getContainer();
        $event = $this->getSmallTestEvent($this->getService($app, EventRepository::class));
        $sectionA = $this->createProgrammeSection($container, $event, 'section A', $areSectionsRequired);
        $sectionB = $this->createProgrammeSection($container, $event, 'section B', $areSectionsRequired);

        $a = $this->createProgramme('2027-06-05 08:00', '2027-06-05 10:00', $sectionA, 5, false);
        $b = $this->createProgramme($startB, '2027-06-05 12:00', $sectionB, $capacityB, $isAutoenrolledB);

        // conflictsWith is symmetric, so both directions must agree
        self::assertSame($expected, $a->conflictsWith($b));
        self::assertSame($expected, $b->conflictsWith($a));
    }

    /**
     * @return array<string, array{int|null, bool, bool, string, bool}>
     */
    public static function conflictProvider(): array
    {
        return [
            'both with capacity and overlapping' => [5, false, true, '2027-06-05 09:00', true],
            'one open' => [null, false, true, '2027-06-05 09:00', false],
            'one autoenrolled' => [5, true, true, '2027-06-05 09:00', false],
            'both with capacity and only touching' => [5, false, true, '2027-06-05 10:00', false],
            'both with capacity in sections that are not required' => [5, false, false, '2027-06-05 09:00', true],
        ];
    }

    private function createProgramme(
        string $start,
        string $end,
        ProgrammeSection $section,
        ?int $capacity,
        bool $isAutoenrolled,
    ): Programme {
        $programme = new Programme();
        $programme->start = DateTimeUtils::getDateTime($start);
        $programme->end = DateTimeUtils::getDateTime($end);
        $programme->capacity = $capacity;
        $programme->isAutoenrolled = $isAutoenrolled;
        $programme->section = $section;

        return $programme;
    }
}
