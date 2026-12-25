<?php

declare(strict_types=1);

namespace Tests\Unit\Seed;

use DateTimeImmutable;
use kissj\Application\ImageUtils;
use kissj\Application\migrations\seeds\programmes\Korbo3026Programmes;
use kissj\Application\migrations\seeds\programmes\Miquik3026Programmes;
use kissj\Application\migrations\seeds\programmes\Navigamus3027Programmes;
use kissj\Application\migrations\seeds\programmes\Obrok3027Programmes;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SeedProgrammesTest extends TestCase
{
    /**
     * @return array<string, array{class-string, string, string, int, list<string>}>
     */
    public static function seedProvider(): array
    {
        return [
            'navigamus' => [Navigamus3027Programmes::class, '2027-06-03', '2027-06-06', 8, ['ist']],
            'korbo' => [Korbo3026Programmes::class, '2026-11-13', '2026-11-17', 59, ['ist']],
            'miquik' => [Miquik3026Programmes::class, '2026-11-13', '2026-11-15', 41, ['pl', 'ist']],
            'obrok' => [
                Obrok3027Programmes::class,
                '2027-05-19',
                '2027-05-23',
                204,
                ['tl', 'tp', 'ist', 'ot', 'guest'],
            ],
        ];
    }

    /**
     * @param class-string $class
     * @param list<string> $allowedRoles
     */
    #[DataProvider('seedProvider')]
    public function testProgrammesAreConsistent(
        string $class,
        string $startDay,
        string $endDay,
        int $expectedCount,
        array $allowedRoles,
    ): void {
        /**
         * @var list<array{
         *     name: string,
         *     description: string,
         *     place: string,
         *     start: string,
         *     end: string,
         *     capacity: int|null,
         *     isAutoenrolled: bool,
         *     roles: list<string>,
         *     section: string,
         * }> $programmes
         */
        $programmes = $class::PROGRAMMES;
        self::assertCount($expectedCount, $programmes);
        /** @var list<array{name: string, isRequired: bool}> $sections */
        $sections = $class::SECTIONS;
        $isRequiredByName = array_column($sections, 'isRequired', 'name');

        $earliest = $startDay . ' 00:00:00';
        $latest = $endDay . ' 23:59:59';

        foreach ($programmes as $index => $programme) {
            $start = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $programme['start']);
            $end = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $programme['end']);
            self::assertInstanceOf(DateTimeImmutable::class, $start);
            self::assertInstanceOf(DateTimeImmutable::class, $end);
            self::assertLessThan($end, $start);
            self::assertGreaterThanOrEqual($earliest, $programme['start']);
            self::assertLessThanOrEqual($latest, $programme['end']);

            self::assertNotSame([], $programme['roles']);
            self::assertSame([], array_diff($programme['roles'], $allowedRoles));
            $isOpen = $programme['isAutoenrolled'] === false && $isRequiredByName[$programme['section']] === false;
            self::assertSame($isOpen ? null : [2, 5, 30][$index % 3], $programme['capacity'], $programme['name']);
            self::assertNotSame('', $programme['name']);
        }
    }

    /**
     * @return array<string, array{class-string, list<array{string, bool, int}>}>
     */
    public static function sectionProvider(): array
    {
        return [
            'navigamus' => [Navigamus3027Programmes::class, [
                ['Doprovodný program', true, 8],
                ['Ceremoniály', false, 0],
            ]],
            'korbo' => [Korbo3026Programmes::class, [
                ['Pohybová', false, 23],
                ['Tvořivá', false, 9],
                ['Kulturní', false, 9],
                ['Přednáška', false, 3],
                ['Debata', false, 3],
                ['Jiné', false, 12],
            ]],
            'miquik' => [Miquik3026Programmes::class, [
                ['Úvodní přednáška', false, 1],
                ['1. sekce', true, 13],
                ['2. sekce', true, 13],
                ['3. sekce', true, 13],
                ['Závěrečná přednáška', false, 1],
            ]],
            'obrok' => [Obrok3027Programmes::class, [
                ['Společný program', false, 15],
                ['V areálu', false, 135],
                ['VaPro', true, 12],
                ['VýRo', true, 18],
                ['Semináře', true, 11],
                ['RoPro', true, 9],
                ['Inspiromat', true, 4],
            ]],
        ];
    }

    /**
     * @param class-string $class
     * @param list<array{string, bool, int}> $expectedSections
     */
    #[DataProvider('sectionProvider')]
    public function testSectionsAndAssignmentsMatchTheSpec(string $class, array $expectedSections): void
    {
        /** @var list<array{name: string, description: string|null, isRequired: bool}> $sections */
        $sections = $class::SECTIONS;
        /** @var list<array{name: string, section: string}> $programmes */
        $programmes = $class::PROGRAMMES;

        $expectedDefinitions = [];
        $expectedCounts = [];
        foreach ($expectedSections as [$name, $isRequired, $count]) {
            $expectedDefinitions[] = ['name' => $name, 'description' => null, 'isRequired' => $isRequired];
            $expectedCounts[$name] = $count;
        }
        self::assertSame($expectedDefinitions, $sections);
        $sectionNames = array_column($sections, 'name');
        self::assertSame($sectionNames, array_values(array_unique($sectionNames)));

        $actualCounts = array_fill_keys(array_keys($expectedCounts), 0);
        foreach ($programmes as $programme) {
            self::assertArrayHasKey($programme['section'], $actualCounts, $programme['name']);
            $actualCounts[$programme['section']]++;
        }
        self::assertSame($expectedCounts, $actualCounts);
    }

    public function testObrokAutoenrolsItsCommonProgramme(): void
    {
        $isRequiredByName = array_column(Obrok3027Programmes::SECTIONS, 'isRequired', 'name');
        self::assertSame('Společný program', array_key_first($isRequiredByName));
        self::assertFalse($isRequiredByName['Společný program']);

        $autoenrolled = array_filter(
            Obrok3027Programmes::PROGRAMMES,
            fn (array $programme): bool => $programme['isAutoenrolled'],
        );
        self::assertCount(15, $autoenrolled);
        foreach ($autoenrolled as $programme) {
            self::assertSame('Společný program', $programme['section'], $programme['name']);
            self::assertSame(['tl', 'tp', 'ist', 'ot', 'guest'], $programme['roles'], $programme['name']);
        }
    }

    public function testObrokOffersEveryPickToTroopMembers(): void
    {
        $picks = array_filter(
            Obrok3027Programmes::PROGRAMMES,
            fn (array $programme): bool => $programme['section'] !== 'Společný program',
        );
        self::assertCount(189, $picks);
        foreach ($picks as $programme) {
            self::assertSame(['ist', 'tl', 'tp'], $programme['roles'], $programme['name']);
            self::assertFalse($programme['isAutoenrolled'], $programme['name']);
        }
    }

    public function testObrokKeepsItsRequiredSections(): void
    {
        $isRequiredByName = array_column(Obrok3027Programmes::SECTIONS, 'isRequired', 'name');

        foreach (['VaPro', 'VýRo', 'Semináře', 'RoPro', 'Inspiromat'] as $name) {
            self::assertTrue($isRequiredByName[$name], $name);
        }
        self::assertFalse($isRequiredByName['V areálu']);
    }

    public function testObrokKeepsItsAreaProgrammeOpen(): void
    {
        $area = array_filter(
            Obrok3027Programmes::PROGRAMMES,
            fn (array $programme): bool => $programme['section'] === 'V areálu',
        );

        self::assertCount(135, $area);
        foreach ($area as $programme) {
            self::assertNull($programme['capacity'], $programme['name']);
        }
    }

    public function testKorboHasOpenProgrammes(): void
    {
        self::assertCount(56, array_filter(
            Korbo3026Programmes::PROGRAMMES,
            static fn (array $programme): bool => $programme['capacity'] === null,
        ));
    }

    public function testMiquikOpensWithOpenLectures(): void
    {
        $lectureSections = ['Úvodní přednáška', 'Závěrečná přednáška'];
        $lectures = array_filter(
            Miquik3026Programmes::PROGRAMMES,
            fn (array $programme): bool => in_array($programme['section'], $lectureSections, true),
        );
        $sectionLectures = array_filter(
            Miquik3026Programmes::PROGRAMMES,
            fn (array $programme): bool => in_array($programme['section'], $lectureSections, true) === false,
        );

        self::assertCount(2, $lectures);
        foreach ($lectures as $programme) {
            self::assertNull($programme['capacity'], $programme['name']);
        }
        self::assertCount(39, $sectionLectures);
        foreach ($sectionLectures as $programme) {
            self::assertIsInt($programme['capacity'], $programme['name']);
        }
    }

    public function testMultilineDescriptionsAreKept(): void
    {
        $hasMultiline = false;
        foreach (Miquik3026Programmes::PROGRAMMES as $programme) {
            $hasMultiline = $hasMultiline || str_contains($programme['description'], "\n");
        }

        self::assertTrue($hasMultiline);
    }

    public function testObrokImagesExistAreValidAndFollowTheThreeOfFourRule(): void
    {
        $withImage = 0;
        $withoutImage = 0;
        foreach (Obrok3027Programmes::PROGRAMMES as $index => $programme) {
            if ($index % 4 === 3) {
                self::assertNull($programme['image'], 'index ' . $index);
                $withoutImage++;
                continue;
            }

            self::assertNotNull($programme['image'], 'index ' . $index);
            $path = __DIR__ . '/../../../src/Application/migrations/seeds/programmes/images/' . $programme['image'];
            self::assertFileExists($path);
            $contents = file_get_contents($path);
            self::assertIsString($contents);
            self::assertTrue(ImageUtils::isSupportedRasterImage($contents), $programme['image']);
            $withImage++;
        }

        self::assertSame(153, $withImage);
        self::assertSame(51, $withoutImage);
    }

    public function testOtherEventsHaveNoImages(): void
    {
        $programmesByEvent = [
            Navigamus3027Programmes::PROGRAMMES,
            Korbo3026Programmes::PROGRAMMES,
            Miquik3026Programmes::PROGRAMMES,
        ];

        foreach ($programmesByEvent as $programmes) {
            foreach ($programmes as $programme) {
                self::assertArrayNotHasKey('image', $programme);
            }
        }
    }
}
