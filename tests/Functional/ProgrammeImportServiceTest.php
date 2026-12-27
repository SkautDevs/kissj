<?php

declare(strict_types=1);

namespace Tests\Functional;

use ArrayObject;
use Dibi\Event as DibiEvent;
use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Export\ExportService;
use kissj\Participant\ParticipantRole;
use kissj\Programme\Import\ProgrammeImportChange;
use kissj\Programme\Import\ProgrammeImportMissingSection;
use kissj\Programme\Import\ProgrammeImportMissingSectionRow;
use kissj\Programme\Import\ProgrammeImportPreview;
use kissj\Programme\Import\ProgrammeImportProblem;
use kissj\Programme\Import\ProgrammeImportRow;
use kissj\Programme\Import\ProgrammeImportService;
use kissj\Programme\Import\ProgrammeListRow;
use kissj\Programme\Place\ProgrammePlaceRepository;
use kissj\Programme\Place\ProgrammePlaceService;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeData;
use kissj\Programme\ProgrammeEnrolmentRepository;
use kissj\Programme\ProgrammeEnrolmentService;
use kissj\Programme\ProgrammeRepository;
use kissj\Programme\ProgrammeSection;
use kissj\Programme\ProgrammeSectionRepository;
use kissj\Programme\ProgrammeService;
use kissj\User\UserRole;
use LeanMapper\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Slim\App;
use Tests\AppTestCase;

class ProgrammeImportServiceTest extends AppTestCase
{
    private const string HEADER = "id\tname\tdescription\tsection\tplace\tstart\tend\tcapacity\t"
        . "isAutoenrolled\troles\tsubcamps";
    private const array VALID_CELLS = [
        '', 'Lezení', 'popis', 'Hry', 'Skála', '2027-05-19 12:00', '2027-05-19 14:00', '10', '0', 'pl,pp', '',
    ];

    #[DataProvider('invalidHeaderProvider')]
    public function testHeaderMismatchIsTheOnlyProblem(string $header): void
    {
        $app = $this->getTestApp();
        $preview = $this->getService($app, ProgrammeImportService::class)
            ->preview($this->getEvent($app), $header . "\n" . $this->row('x', '', 'only', 'three'));

        self::assertCount(1, $preview->problems);
        self::assertSame([1, 'invalidHeader'], [$preview->problems[0]->rowNumber, $preview->problems[0]->type->value]);
        self::assertSame([], $preview->creates);
        self::assertSame([], $preview->updates);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidHeaderProvider(): array
    {
        return [
            'renamed column' => [
                "id\ttitle\tdescription\tsection\tplace\tstart\tend\tcapacity\tisAutoenrolled\troles\tsubcamps",
            ],
            'missing column' => ["id\tname\tdescription\tsection\tplace\tstart\tend\tcapacity\tisAutoenrolled"],
            'extra column' => [
                "id\tname\tdescription\tsection\tplace\tstart\tend\tcapacity\tisAutoenrolled\troles\tsubcamps\tx",
            ],
            'reordered columns' => [
                "name\tid\tdescription\tsection\tplace\tstart\tend\tcapacity\tisAutoenrolled\troles\tsubcamps",
            ],
            'capitalised' => [
                "ID\tname\tdescription\tsection\tplace\tstart\tend\tcapacity\tisAutoenrolled\troles\tsubcamps",
            ],
            'empty paste' => [''],
        ];
    }

    #[DataProvider('delimiterProvider')]
    public function testDelimiterIsDetectedFromTheHeaderLine(string $pasted): void
    {
        $app = $this->getTestApp();
        $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');

        $preview = $this->getService($app, ProgrammeImportService::class)->preview($this->getEvent($app), $pasted);

        self::assertSame([], $this->problemsOf($preview));
        self::assertSame('Lezení', $preview->creates[0]->values->name);
        self::assertSame('a, b; c', $preview->creates[0]->values->description);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function delimiterProvider(): array
    {
        return [
            'tab' => [self::HEADER . "\n\tLezení\ta, b; c\tHry\t\t2027-05-19 12:00\t2027-05-19 14:00\t10\t0\tpl\t"],
            'comma' => [
                "id,name,description,section,place,start,end,capacity,isAutoenrolled,roles,subcamps\n"
                . ',Lezení,"a, b; c",Hry,,2027-05-19 12:00,2027-05-19 14:00,10,0,pl,',
            ],
            'semicolon' => [
                "id;name;description;section;place;start;end;capacity;isAutoenrolled;roles;subcamps\n"
                . ';Lezení;"a, b; c";Hry;;2027-05-19 12:00;2027-05-19 14:00;10;0;pl;',
            ],
        ];
    }

    public function testClipboardPasteWithBomCrlfAndQuotedMultilineCell(): void
    {
        $app = $this->getTestApp();
        $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');
        $pasted = "\u{FEFF}" . self::HEADER . "\r\n"
            . "\tKoncert\t\"První řádek\r\nDruhý \"\"citát\"\"\"\tHry\t\t"
            . "2027-05-19 12:00\t2027-05-19 13:00\t5\t0\tist\t\r\n";

        $preview = $this->getService($app, ProgrammeImportService::class)->preview($this->getEvent($app), $pasted);

        self::assertSame([], $this->problemsOf($preview));
        self::assertCount(1, $preview->creates);
        self::assertSame('Koncert', $preview->creates[0]->values->name);
        self::assertSame("První řádek\nDruhý \"citát\"", $preview->creates[0]->values->description);
    }

    public function testBareCarriageReturnInPastedCellBecomesLineFeed(): void
    {
        $app = $this->getTestApp();
        $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');
        $pasted = self::HEADER . "\r"
            . "\tKoncert\t\"první\rdruhý\"\tHry\t\t2027-05-19 12:00\t2027-05-19 13:00\t5\t0\tist\t";

        $preview = $this->getService($app, ProgrammeImportService::class)->preview($this->getEvent($app), $pasted);

        self::assertSame([], $this->problemsOf($preview));
        self::assertSame("první\ndruhý", $preview->creates[0]->values->description);
    }

    public function testStoredDescriptionWithBareCarriageReturnIsUnchangedWhenPastedWithLineFeed(): void
    {
        $app = $this->getTestApp();
        $section = $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');
        $programme = $this->createProgramme($app, 'Lezení', $section, 'Skála', description: "první\rdruhý");

        $preview = $this->getService($app, ProgrammeImportService::class)->preview(
            $this->getEvent($app),
            $this->toClipboard([
                ProgrammeListRow::HEADER,
                array_replace(self::VALID_CELLS, [0 => (string)$programme->id, 2 => "první\ndruhý"]),
            ]),
        );

        self::assertSame([], $this->problemsOf($preview));
        self::assertSame(1, $preview->unchangedCount);
    }

    public function testRowNumbersFollowThePasteAfterAMultilineCell(): void
    {
        $app = $this->getTestApp();
        $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');

        $preview = $this->preview(
            $app,
            $this->validRow([2 => "\"a\nb\""]),
            $this->validRow([1 => 'Další', 7 => '0']),
        );

        self::assertSame([[3, 'invalidCapacity', '0']], $this->problemsOf($preview));
    }

    public function testTrailingEmptyColumnIsAcceptedInHeaderAndRows(): void
    {
        $app = $this->getTestApp();
        $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');

        $preview = $this->getService($app, ProgrammeImportService::class)->preview(
            $this->getEvent($app),
            self::HEADER . "\t\n" . $this->validRow() . "\t\n" . $this->validRow([1 => 'Další']) . "\t\t",
        );

        self::assertSame([], $this->problemsOf($preview));
        self::assertCount(2, $preview->creates);
    }

    public function testTrailingNonEmptyExtraCellIsAWrongCellCount(): void
    {
        $app = $this->getTestApp();
        $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');

        $preview = $this->preview($app, $this->validRow() . "\tx");

        self::assertSame([[2, 'wrongCellCount', '12']], $this->problemsOf($preview));
    }

    public function testEmptyRolesCellIsNotDroppedAsTrailingColumn(): void
    {
        $app = $this->getTestApp();
        $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');

        $preview = $this->preview($app, $this->validRow([9 => '']));

        self::assertSame([], $this->problemsOf($preview));
        self::assertSame([], $preview->creates[0]->values->roles);
    }

    public function testLeadingBlankLinesBeforeTheHeaderAreSkipped(): void
    {
        $app = $this->getTestApp();
        $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');

        $preview = $this->getService($app, ProgrammeImportService::class)->preview(
            $this->getEvent($app),
            "\n  \n\t\n" . self::HEADER . "\n" . $this->validRow([7 => '0']),
        );

        self::assertSame([[2, 'invalidCapacity', '0']], $this->problemsOf($preview));
    }

    public function testCrlfEverywhereEqualsLf(): void
    {
        $app = $this->getTestApp();
        $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');
        $service = $this->getService($app, ProgrammeImportService::class);
        $lf = self::HEADER . "\n" . "\tKoncert\t\"a\nb\"\tHry\t\t2027-05-19 12:00\t2027-05-19 13:00\t5\t0\tist\t\n"
            . $this->validRow([4 => '']);

        $fromLf = $service->preview($this->getEvent($app), $lf);
        $fromCrlf = $service->preview($this->getEvent($app), str_replace("\n", "\r\n", $lf));

        self::assertSame([], $this->problemsOf($fromCrlf));
        self::assertCount(2, $fromCrlf->creates);
        self::assertSame("a\nb", $fromCrlf->creates[0]->values->description);
        self::assertSame(
            array_map(static fn (ProgrammeImportRow $row): array => $row->values->toCells(), $fromLf->creates),
            array_map(static fn (ProgrammeImportRow $row): array => $row->values->toCells(), $fromCrlf->creates),
        );
    }

    public function testUnquotedCellStartingWithQuoteShowsAsVisibleDiff(): void
    {
        $app = $this->getTestApp();
        $section = $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');
        $programme = $this->createProgramme($app, '"Velká" hra', $section, 'Skála');

        $preview = $this->preview($app, $this->validRow([0 => (string)$programme->id, 1 => '"Velká" hra']));

        self::assertSame([], $this->problemsOf($preview));
        self::assertCount(1, $preview->updates);
        self::assertSame([['name', '"Velká" hra', 'Velká hra']], $this->changesOf($preview->updates[0]));
    }

    public function testQuotedCellWithDoubledQuotesIsReadExactly(): void
    {
        $app = $this->getTestApp();
        $section = $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');
        $programme = $this->createProgramme($app, '"Velká" hra', $section, 'Skála');

        $preview = $this->preview($app, $this->validRow([0 => (string)$programme->id, 1 => '"""Velká"" hra"']));

        self::assertSame([], $this->problemsOf($preview));
        self::assertSame(1, $preview->unchangedCount);
    }

    public function testUnbalancedLeadingQuoteIsARowErrorNotAColumnShift(): void
    {
        $app = $this->getTestApp();
        $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');

        $preview = $this->preview($app, $this->validRow([1 => '"Velká hra']), $this->validRow([1 => 'Další']));

        self::assertSame([[2, 'wrongCellCount', '2']], $this->problemsOf($preview));
        self::assertSame([], $preview->creates);
        self::assertFalse($preview->canApply());
    }

    public function testQuotesOpenedInOneRowAndClosedInTheNextMergeThemIntoOneVisibleUpdate(): void
    {
        $app = $this->getTestApp();
        $section = $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');
        $programme = $this->createProgramme($app, 'Lezení', $section, 'Skála');

        $preview = $this->preview(
            $app,
            $this->validRow([0 => (string)$programme->id, 1 => '"Hello']),
            $this->validRow([1 => 'world"']),
        );

        self::assertSame([], $this->problemsOf($preview));
        self::assertSame([], $preview->creates);
        self::assertCount(1, $preview->updates);
        self::assertSame(
            [[
                'name',
                'Lezení',
                "Hello\tpopis\tHry\tSkála\t2027-05-19 12:00\t2027-05-19 14:00\t10\t0\tpl,pp\t\n\tworld",
            ]],
            $this->changesOf($preview->updates[0]),
        );
    }

    public function testFingerprintIgnoresLineEndingsBomAndLeadingBlankLines(): void
    {
        $app = $this->getTestApp();
        $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');
        $service = $this->getService($app, ProgrammeImportService::class);
        $event = $this->getEvent($app);
        $text = self::HEADER . "\n" . $this->validRow();

        self::assertSame(
            $service->preview($event, $text)->fingerprint,
            $service->preview($event, "\u{FEFF}\r\n" . str_replace("\n", "\r\n", $text))->fingerprint,
        );
        self::assertNotSame(
            $service->preview($event, $text)->fingerprint,
            $service->preview($event, str_replace('Lezení', 'Plavání', $text))->fingerprint,
        );
    }

    public function testFingerprintChangesWhenStoredProgrammeChangesAfterThePreview(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $programme = $this->createProgramme($app, 'Lezení', $section, 'Skála');
        $text = self::HEADER . "\n" . $this->validRow([0 => (string)$programme->id]);
        $service = $this->getService($app, ProgrammeImportService::class);
        $before = $service->preview($event, $text);

        $programme->capacity = 30;
        $this->getService($app, ProgrammeRepository::class)->persist($programme);
        $after = $service->preview($event, $text);

        self::assertCount(0, $before->updates);
        self::assertCount(1, $after->updates);
        self::assertNotSame($before->fingerprint, $after->fingerprint);
    }

    public function testCapacityOnlyUpdateKeepsStoredTimesFromBothOccurrencesOfTheRepeatedAutumnHour(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $programmeService = $this->getService($app, ProgrammeService::class);
        $programmes = array_map(
            fn (string $name, string $start): Programme => $programmeService->createProgramme(
                $event,
                new ProgrammeData(
                    $name,
                    'popis',
                    DateTimeUtils::getDateTime($start),
                    DateTimeUtils::getDateTime('2027-10-31 05:00:00+01:00'),
                    10,
                    false,
                    [ParticipantRole::PatrolLeader],
                    [],
                    $section,
                    null,
                    [],
                ),
            ),
            ['Pozdní', 'Dřívější'],
            ['2027-10-31 02:30:00+01:00', '2027-10-31 02:30:00+02:00'],
        );
        $storedStarts = array_map(
            static fn (Programme $programme): int => $programme->start->getTimestamp(),
            $programmes,
        );

        $this->getService($app, ProgrammeImportService::class)->apply($event, implode("\n", [
            self::HEADER,
            $this->row(
                (string)$programmes[0]->id,
                'Pozdní',
                'popis',
                'Hry',
                '',
                '2027-10-31 02:30',
                '2027-10-31 05:00',
                '25',
                '0',
                'pl',
                '',
            ),
            $this->row(
                (string)$programmes[1]->id,
                'Dřívější',
                'popis',
                'Hry',
                '',
                '2027-10-31 02:30',
                '2027-10-31 05:00',
                '25',
                '0',
                'pl',
                '',
            ),
        ]), $this->createAdminUser($app, UserRole::ProgrammeAdmin));

        $repository = $this->getService($app, ProgrammeRepository::class);
        $reloaded = array_map(
            static fn (Programme $programme): Programme => $repository->getActiveById($programme->id, $event),
            $programmes,
        );
        self::assertSame(
            [25, 25],
            array_map(static fn (Programme $programme): ?int => $programme->capacity, $reloaded),
        );
        self::assertSame(
            $storedStarts,
            array_map(static fn (Programme $programme): int => $programme->start->getTimestamp(), $reloaded),
        );
    }

    /**
     * @param array<int, string> $overrides cell index => value
     * @param array<string, int> $expectedPrices
     * @param array<string, int> $expectedDroppedPrices
     */
    #[DataProvider('droppedPricesProvider')]
    public function testImportReportsThePricesItDrops(
        array $overrides,
        array $expectedPrices,
        array $expectedDroppedPrices,
    ): void {
        $app = $this->getTestApp();
        $this->setEventType($app->getContainer(), 'navigamus', 'test-event-slug');
        $event = $this->getEvent($app);
        $priced = $this->createPricedProgramme($app, $event, ['ist' => 150, 'guest' => 90]);
        $csv = self::HEADER . "\n" . $this->validRow(array_replace(
            [0 => (string)$priced->id, 1 => 'Placené lezení', 7 => '25', 9 => 'ist,guest'],
            $overrides,
        ));

        $result = $this->getService($app, ProgrammeImportService::class)
            ->apply($event, $csv, $this->createAdminUser($app, UserRole::ProgrammeAdmin));

        self::assertSame([], $this->problemsOf($result));
        self::assertSame($expectedDroppedPrices, $result->updates[0]->droppedPrices);
        self::assertCount($expectedDroppedPrices === [] ? 0 : 1, $result->getUpdatesDroppingPrices());
        self::assertSame(
            $expectedPrices,
            $this->getService($app, ProgrammeRepository::class)->getActiveById($priced->id, $event)->prices,
        );
    }

    /**
     * @return array<string, array{array<int, string>, array<string, int>, array<string, int>}>
     */
    public static function droppedPricesProvider(): array
    {
        return [
            'roles stay' => [[], ['ist' => 150, 'guest' => 90], []],
            'one role removed' => [[9 => 'ist'], ['ist' => 150], ['guest' => 90]],
            'switched to autoenrolled' => [[8 => '1'], [], ['ist' => 150, 'guest' => 90]],
        ];
    }

    public function testFingerprintChangesWhenAPriceToBeDroppedChanges(): void
    {
        $app = $this->getTestApp();
        $this->setEventType($app->getContainer(), 'navigamus', 'test-event-slug');
        $event = $this->getEvent($app);
        $priced = $this->createPricedProgramme($app, $event, ['ist' => 150]);
        $row = $this->validRow([0 => (string)$priced->id, 1 => 'Placené lezení', 8 => '1', 9 => 'ist']);
        $before = $this->preview($app, $row)->fingerprint;

        $priced->prices = ['ist' => 200];
        $this->getService($app, ProgrammeRepository::class)->persist($priced);

        self::assertNotSame($before, $this->preview($app, $row)->fingerprint);
    }

    public function testImportWithoutPaidProgrammesReportsNoDroppedPrices(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $priced = $this->createPricedProgramme($app, $event, []);
        $priced->prices = ['ist' => 150];
        $this->getService($app, ProgrammeRepository::class)->persist($priced);

        $preview = $this->preview(
            $app,
            $this->validRow([0 => (string)$priced->id, 1 => 'Placené lezení', 8 => '1', 9 => 'ist']),
        );

        self::assertCount(1, $preview->updates);
        self::assertSame([], $preview->getUpdatesDroppingPrices());
    }

    public function testImportKeepsThePricesOfAnUpdatedProgrammeAndCreatesNewOnesFree(): void
    {
        $app = $this->getTestApp();
        $this->setEventType($app->getContainer(), 'navigamus', 'test-event-slug');
        $event = $this->getEvent($app);
        $priced = $this->createPricedProgramme($app, $event, ['ist' => 150]);

        $result = $this->getService($app, ProgrammeImportService::class)->apply($event, implode("\n", [
            self::HEADER,
            $this->validRow([0 => (string)$priced->id, 1 => 'Placené lezení', 7 => '25', 9 => 'ist']),
            $this->validRow([1 => 'Nové lezení', 9 => 'ist']),
        ]), $this->createAdminUser($app, UserRole::ProgrammeAdmin));

        self::assertSame([], $this->problemsOf($result));
        $programmes = $this->getService($app, ProgrammeRepository::class)->findActiveForEvent($event);
        $pricesByName = array_column(
            array_map(
                static fn (Programme $programme): array => [$programme->name, $programme->capacity, $programme->prices],
                $programmes,
            ),
            null,
            0,
        );
        self::assertSame(['Placené lezení', 25, ['ist' => 150]], $pricesByName['Placené lezení']);
        self::assertSame(['Nové lezení', 10, []], $pricesByName['Nové lezení']);
    }

    public function testBackslashBeforeQuoteIsReadLiterally(): void
    {
        $app = $this->getTestApp();
        $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');
        $pasted = "id,name,description,section,place,start,end,capacity,isAutoenrolled,roles,subcamps\n"
            . ',Cesta,"C:\\dir\\""x""",Hry,,2027-05-19 12:00,2027-05-19 14:00,10,0,pl,';

        $preview = $this->getService($app, ProgrammeImportService::class)->preview($this->getEvent($app), $pasted);

        self::assertSame([], $this->problemsOf($preview));
        self::assertSame('C:\\dir\\"x"', $preview->creates[0]->values->description);
    }

    #[DataProvider('formulaGuardProvider')]
    public function testFormulaGuardIsStrippedBeforeTrim(string $cell, string $expected): void
    {
        $app = $this->getTestApp();
        $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');

        $preview = $this->preview($app, $this->validRow([2 => $cell]));

        self::assertSame($expected, $preview->creates[0]->values->description);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function formulaGuardProvider(): array
    {
        return [
            'guarded dash' => ["'- odrážka", '- odrážka'],
            'guarded equals' => ["'=1+1", '=1+1'],
            'guarded apostrophe' => ["''citace", "'citace"],
            'plain apostrophe stays' => ["'text", "'text"],
            'guard behind spaces is not a guard' => ["  '-x  ", "'-x"],
            'outer spaces trimmed' => ['  popis  ', 'popis'],
        ];
    }

    public function testFullyEmptyRowsAreSkippedAndRowNumbersFollowThePaste(): void
    {
        $app = $this->getTestApp();
        $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');

        $preview = $this->preview($app, '', str_repeat("\t", 9), '   ', $this->validRow([7 => '0']), '');

        self::assertSame([[5, 'invalidCapacity', '0']], $this->problemsOf($preview));
    }

    public function testRowWithWrongCellCountIsARowError(): void
    {
        $app = $this->getTestApp();
        $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');
        $nine = array_slice(self::VALID_CELLS, 0, 9);

        $preview = $this->preview($app, $this->row(...$nine), $this->row(...self::VALID_CELLS, ...['extra']));

        self::assertSame([[2, 'wrongCellCount', '9'], [3, 'wrongCellCount', '12']], $this->problemsOf($preview));
    }

    public function testRowWithoutIdIsCreatedAndRowWithIdUpdatesInPlaceAndPreviewWritesNothing(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $existing = $this->createProgramme($app, 'Lezení', $section, 'Skála');

        $preview = $this->preview(
            $app,
            $this->validRow([0 => (string)$existing->id, 7 => '25']),
            $this->validRow([1 => 'Plavání']),
        );

        self::assertSame([], $this->problemsOf($preview));
        self::assertSame($existing->id, $preview->updates[0]->programme?->id);
        self::assertSame([['capacity', '10', '25']], $this->changesOf($preview->updates[0]));
        self::assertNull($preview->creates[0]->programme);
        self::assertSame('Plavání', $preview->creates[0]->values->name);
        self::assertTrue($preview->canApply());
        $programmeRepository = $this->getService($app, ProgrammeRepository::class);
        self::assertSame(10, $programmeRepository->getActiveById($existing->id, $event)->capacity);
        self::assertCount(1, $programmeRepository->findActiveForEvent($event));
    }

    public function testProgrammesMissingFromThePasteAreNotTouched(): void
    {
        $app = $this->getTestApp();
        $section = $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');
        $listed = $this->createProgramme($app, 'Lezení', $section, 'Skála');
        $this->createProgramme($app, 'Plavání', $section, 'Skála', '2027-05-20 12:00', '2027-05-20 14:00');

        $preview = $this->preview($app, $this->validRow([0 => (string)$listed->id]));

        self::assertSame(1, $preview->unchangedCount);
        self::assertSame([], $preview->updates);
        self::assertSame([], $preview->creates);
        self::assertFalse($preview->canApply());
    }

    public function testEmptyCellsMeanEmptyValues(): void
    {
        $app = $this->getTestApp();
        $section = $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');
        $programme = $this->createProgramme($app, 'Lezení', $section, 'Skála');

        $preview = $this->preview($app, $this->validRow([0 => (string)$programme->id, 2 => '', 4 => '', 9 => '']));

        self::assertSame(
            [['description', 'popis', ''], ['place', 'Skála', ''], ['roles', 'pl,pp', '']],
            $this->changesOf($preview->updates[0]),
        );
    }

    public function testUnknownPlaceIsListedButNotCreatedByPreview(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $this->getService($app, ProgrammePlaceService::class)->findOrCreateByName($event, 'Skála');

        $preview = $this->preview(
            $app,
            $this->validRow([1 => 'A', 4 => 'Nové místo']),
            $this->validRow([1 => 'B', 4 => 'Nové místo']),
            $this->validRow([1 => 'C', 4 => 'Skála']),
            $this->validRow([1 => 'D', 4 => 'skála']),
        );

        self::assertSame(['Nové místo', 'skála'], $preview->newPlaceNames);
        self::assertNull(
            $this->getService($app, ProgrammePlaceRepository::class)->findForEventByName($event, 'Nové místo'),
        );
    }

    public function testSectionIsMatchedByNameAndNeverCreated(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $container = $app->getContainer();
        $this->createProgrammeSection($container, $event, 'Hry');
        $vapro = $this->createProgrammeSection($container, $event, 'Vapro');
        $vapro->description = '1. blok';
        $this->getService($app, ProgrammeSectionRepository::class)->persist($vapro);

        $preview = $this->preview(
            $app,
            $this->validRow([1 => 'A', 3 => 'Vapro']),
            $this->validRow([1 => 'B', 3 => 'Vapro (1. blok)']),
            $this->validRow([1 => 'C', 3 => 'Neexistuje']),
        );

        self::assertSame($vapro->id, $preview->creates[0]->values->section->id);
        self::assertSame([], $this->problemsOf($preview));
        self::assertSame(
            [['Vapro (1. blok)', [[3, 'B']]], ['Neexistuje', [[4, 'C']]]],
            $this->missingSectionsOf($preview),
        );
        self::assertCount(2, $this->getService($app, ProgrammeSectionRepository::class)->findForEvent($event));
    }

    #[DataProvider('invalidCellProvider')]
    public function testInvalidCellIsARowError(int $column, string $cell, string $type, string $value): void
    {
        $app = $this->getTestApp();
        $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');

        $preview = $this->preview($app, $this->validRow([$column => $cell]));

        self::assertSame([[2, $type, $value]], $this->problemsOf($preview));
        self::assertFalse($preview->canApply());
    }

    /**
     * @return array<string, array{int, string, string, string}>
     */
    public static function invalidCellProvider(): array
    {
        return [
            'id not a number' => [0, 'abc', 'invalidId', 'abc'],
            'id negative' => [0, '-1', 'invalidId', '-1'],
            'id decimal' => [0, '1.0', 'invalidId', '1.0'],
            'id zero' => [0, '0', 'invalidId', '0'],
            'name missing' => [1, '', 'missingName', ''],
            'start words' => [5, 'zítra', 'invalidStart', 'zítra'],
            'start month 13' => [5, '2027-13-01 12:00', 'invalidStart', '2027-13-01 12:00'],
            'start 31 February' => [5, '31.2.2027 12:00', 'invalidStart', '31.2.2027 12:00'],
            'start without time' => [5, '2027-05-19', 'invalidStart', '2027-05-19'],
            'start hour 24' => [5, '2027-05-19 24:00', 'invalidStart', '2027-05-19 24:00'],
            'start US Excel' => [5, '5/19/2027 12:00 PM', 'invalidStart', '5/19/2027 12:00 PM'],
            'start two-digit year' => [5, '19.5.27 12:00', 'invalidStart', '19.5.27 12:00'],
            'end words' => [6, 'konec', 'invalidEnd', 'konec'],
            'capacity zero' => [7, '0', 'invalidCapacity', '0'],
            'capacity negative' => [7, '-3', 'invalidCapacity', '-3'],
            'capacity decimal' => [7, '2.5', 'invalidCapacity', '2.5'],
            'capacity words' => [7, 'deset', 'invalidCapacity', 'deset'],
            'capacity over db int' => [7, '2147483648', 'invalidCapacity', '2147483648'],
            'autoenrolled word' => [8, 'ano', 'invalidAutoenrolled', 'ano'],
            'autoenrolled empty' => [8, '', 'invalidAutoenrolled', ''],
            'autoenrolled true' => [8, 'true', 'invalidAutoenrolled', 'true'],
            'unknown role' => [9, 'pl,xx', 'unknownRole', 'xx'],
            'uppercase role' => [9, 'PL', 'unknownRole', 'PL'],
        ];
    }

    #[DataProvider('acceptedDateTimeProvider')]
    public function testAcceptedDateTimeFormats(string $cell, string $expected): void
    {
        $app = $this->getTestApp();
        $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');

        $preview = $this->preview($app, $this->validRow([5 => $cell, 6 => '2027-05-20 12:00']));

        self::assertSame([], $this->problemsOf($preview));
        $start = $preview->creates[0]->values->start;
        self::assertSame($expected, $start->format('Y-m-d H:i:s'));
        self::assertSame('Europe/Berlin', $start->getTimezone()->getName());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function acceptedDateTimeProvider(): array
    {
        return [
            'iso with space' => ['2027-05-19 12:00', '2027-05-19 12:00:00'],
            'iso with T' => ['2027-05-19T12:00', '2027-05-19 12:00:00'],
            'iso without leading zero' => ['2027-5-9 9:05', '2027-05-09 09:05:00'],
            'iso with seconds (Google Sheets)' => ['2027-05-19 12:00:00', '2027-05-19 12:00:00'],
            'iso T with seconds' => ['2027-05-19T12:00:00', '2027-05-19 12:00:00'],
            'czech' => ['19.5.2027 12:00', '2027-05-19 12:00:00'],
            'czech with spaces after dots' => ['19. 5. 2027 12:00', '2027-05-19 12:00:00'],
            'czech with leading zeros (Excel)' => ['19.05.2027 12:00', '2027-05-19 12:00:00'],
            'czech seconds are dropped' => ['19.05.2027 12:00:45', '2027-05-19 12:00:00'],
            'czech single-digit hour' => ['19.5.2027 9:05', '2027-05-19 09:05:00'],
        ];
    }

    #[DataProvider('endNotAfterStartProvider')]
    public function testEndMustBeAfterStart(string $end): void
    {
        $app = $this->getTestApp();
        $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');

        self::assertSame(
            [[2, 'endNotAfterStart', '']],
            $this->problemsOf($this->preview($app, $this->validRow([5 => '2027-05-19 12:00', 6 => $end]))),
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function endNotAfterStartProvider(): array
    {
        return ['equal' => ['2027-05-19 12:00'], 'before' => ['19.5.2027 11:59']];
    }

    #[DataProvider('equivalentRolesProvider')]
    public function testRolesAreComparedOrderInsensitively(string $roles): void
    {
        $app = $this->getTestApp();
        $section = $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');
        $programme = $this->createProgramme($app, 'Lezení', $section, 'Skála');

        $preview = $this->preview($app, $this->validRow([0 => (string)$programme->id, 9 => $roles]));

        self::assertSame([], $this->problemsOf($preview));
        self::assertSame(1, $preview->unchangedCount);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function equivalentRolesProvider(): array
    {
        return [
            'reversed' => ['pp,pl'],
            'spaces' => [' pp , pl '],
            'repeated' => ['pl,pl,pp'],
            'trailing comma' => ['pl,pp,'],
        ];
    }

    public function testIdOfOtherEventDeletedOrUnknownProgrammeIsARowError(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $otherEvent = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $foreign = $this->createProgramme(
            $app,
            'Cizí',
            $this->createProgrammeSection($app->getContainer(), $otherEvent, 'Hry'),
        );
        $deleted = $this->createProgramme($app, 'Smazaný', $section);
        $this->getService($app, ProgrammeService::class)->deleteProgramme($deleted);

        $preview = $this->preview(
            $app,
            $this->validRow([0 => (string)$foreign->id]),
            $this->validRow([0 => (string)$deleted->id]),
            $this->validRow([0 => '999999']),
        );

        self::assertSame(
            [
                [2, 'unknownId', (string)$foreign->id],
                [3, 'unknownId', (string)$deleted->id],
                [4, 'unknownId', '999999'],
            ],
            $this->problemsOf($preview),
        );
    }

    public function testIdUsedTwiceIsARowError(): void
    {
        $app = $this->getTestApp();
        $section = $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');
        $programme = $this->createProgramme($app, 'Lezení', $section, 'Skála');
        $id = (string)$programme->id;

        $preview = $this->preview($app, $this->validRow([0 => $id]), $this->validRow([0 => $id, 7 => '25']));

        self::assertSame([[3, 'duplicateId', $id]], $this->problemsOf($preview));
    }

    public function testIdlessRowMatchingExistingProgrammeIsARowError(): void
    {
        $app = $this->getTestApp();
        $section = $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');
        $existing = $this->createProgramme($app, 'Lezení', $section, 'Skála');

        $preview = $this->preview(
            $app,
            $this->validRow([7 => '99', 2 => 'jiný popis']),
            $this->validRow([6 => '2027-05-19 15:00']),
        );

        self::assertSame([[2, 'alreadyExists', '#' . $existing->id]], $this->problemsOf($preview));
        self::assertCount(1, $preview->creates);
        self::assertSame(3, $preview->creates[0]->rowNumber);
    }

    public function testTwoIdenticalIdlessRowsAreARowError(): void
    {
        $app = $this->getTestApp();
        $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');

        $preview = $this->preview($app, $this->validRow(), $this->validRow([7 => '5']));

        self::assertSame([[3, 'duplicateInPaste', '2']], $this->problemsOf($preview));
    }

    public function testSubcampsAreStoredInOptionOrderWhateverTheCellOrder(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $this->createProgrammeSection($app->getContainer(), $event, 'Hry');

        $preview = $this->getService($app, ProgrammeImportService::class)->preview(
            $event,
            self::HEADER . "\n" . $this->validRow([10 => 'green, orange']),
        );

        self::assertSame([], $this->problemsOf($preview));
        self::assertSame(['orange', 'green'], $preview->creates[0]->values->subcamps);
    }

    public function testApplyStoresTheSubcamps(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $this->createProgrammeSection($app->getContainer(), $event, 'Hry');

        $this->getService($app, ProgrammeImportService::class)->apply(
            $event,
            self::HEADER . "\n" . $this->validRow([10 => 'white,purple']),
            $this->createAdminUser($app),
        );

        $created = $this->getService($app, ProgrammeRepository::class)->findActiveForEvent($event);
        self::assertCount(1, $created);
        self::assertSame(['purple', 'white'], $created[0]->subcamps);
    }

    public function testDownloadedListWithSubcampsPastedBackIsUnchanged(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $this->createProgramme($app, 'Služba', $section, 'Skála', subcamps: ['orange', 'green']);
        $this->createProgramme($app, 'Pro všechny', $section, 'Skála');

        $preview = $this->getService($app, ProgrammeImportService::class)->preview(
            $event,
            $this->toClipboard($this->getService($app, ExportService::class)->programmeListToCSV($event)),
        );

        self::assertSame([], $this->problemsOf($preview));
        self::assertSame(2, $preview->unchangedCount);
        self::assertSame([], $preview->updates);
    }

    public function testSubcampsStoredOutOfOptionOrderPastedBackFromTheDownloadAreUnchanged(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $programme = $this->createProgramme($app, 'Služba', $section, 'Skála', subcamps: ['purple', 'orange']);
        self::assertSame(
            ['purple', 'orange'],
            $this->getService($app, ProgrammeRepository::class)->get($programme->id)->subcamps,
        );

        $preview = $this->getService($app, ProgrammeImportService::class)->preview(
            $event,
            $this->toClipboard($this->getService($app, ExportService::class)->programmeListToCSV($event)),
        );

        self::assertSame([], $this->problemsOf($preview));
        self::assertSame(1, $preview->unchangedCount);
        self::assertSame([], $preview->updates);
    }

    public function testChangingTheSubcampsOfAProgrammeIsAnUpdate(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $programme = $this->createProgramme($app, 'Lezení', $section, 'Skála', subcamps: ['orange']);

        $preview = $this->getService($app, ProgrammeImportService::class)->preview(
            $event,
            self::HEADER . "\n" . $this->validRow([0 => (string)$programme->id, 10 => 'orange,white']),
        );

        self::assertSame([], $this->problemsOf($preview));
        self::assertSame([['subcamps', 'orange', 'orange,white']], $this->changesOf($preview->updates[0]));
    }

    #[DataProvider('unknownSubcampProvider')]
    public function testUnknownSubcampIsARowError(string $eventType, string $cell, string $expectedValue): void
    {
        $app = $this->getTestApp();
        $event = $eventType === 'obrok' ? $this->getObrokTestEvent($app) : $this->getEvent($app);
        $this->createProgrammeSection($app->getContainer(), $event, 'Hry');

        $preview = $this->getService($app, ProgrammeImportService::class)->preview(
            $event,
            self::HEADER . "\n" . $this->validRow([10 => $cell]),
        );

        self::assertSame([[2, 'unknownSubcamp', $expectedValue]], $this->problemsOf($preview));
        self::assertFalse($preview->canApply());
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function unknownSubcampProvider(): array
    {
        return [
            'unknown code on obrok' => ['obrok', 'blue', 'blue'],
            'one unknown among known' => ['obrok', 'orange,blue', 'blue'],
            'uppercase code' => ['obrok', 'Orange', 'Orange'],
            'any code on event without subcamps' => ['default', 'orange', 'orange'],
        ];
    }

    public function testRowsDifferingOnlyInSubcampsAreNotDuplicates(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $this->createProgrammeSection($app->getContainer(), $event, 'Hry');

        $preview = $this->getService($app, ProgrammeImportService::class)->preview(
            $event,
            implode("\n", [
                self::HEADER,
                $this->validRow([1 => 'Služba', 10 => 'orange']),
                $this->validRow([1 => 'Služba', 10 => 'green']),
            ]),
        );

        self::assertSame([], $this->problemsOf($preview));
        self::assertCount(2, $preview->creates);
    }

    public function testRowsWithEqualSubcampsAreDuplicates(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $this->createProgrammeSection($app->getContainer(), $event, 'Hry');

        $preview = $this->getService($app, ProgrammeImportService::class)->preview(
            $event,
            implode("\n", [
                self::HEADER,
                $this->validRow([1 => 'Služba', 10 => 'orange,green']),
                $this->validRow([1 => 'Služba', 10 => 'green,orange']),
            ]),
        );

        self::assertSame([[3, 'duplicateInPaste', '2']], $this->problemsOf($preview));
    }

    public function testTenColumnPasteIsAnInvalidHeader(): void
    {
        $app = $this->getTestApp();
        $oldHeader = "id\tname\tdescription\tsection\tplace\tstart\tend\tcapacity\tisAutoenrolled\troles";

        $preview = $this->getService($app, ProgrammeImportService::class)
            ->preview($this->getEvent($app), $oldHeader . "\n" . $this->row('', 'Lezení'));

        self::assertSame([[1, 'invalidHeader', $oldHeader]], $this->problemsOf($preview));
    }

    public function testAnEmptyCapacityCellMeansAnOpenProgramme(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $this->createProgrammeSection($app->getContainer(), $event, 'Hry');

        $preview = $this->getService($app, ProgrammeImportService::class)->apply(
            $event,
            self::HEADER . "\n" . $this->validRow([7 => '']),
            $this->createAdminUser($app, UserRole::ProgrammeAdmin),
        );

        self::assertSame([], $this->problemsOf($preview));
        $programmes = $this->getService($app, ProgrammeRepository::class)->findActiveForEvent($event);
        self::assertCount(1, $programmes);
        self::assertNull($programmes[0]->capacity);
    }

    public function testEmptyingTheCapacityKeepsTheEnrolments(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $stored = $this->createProgramme($app, 'Lezení', $section, 'Skála');
        $this->getService($app, ProgrammeEnrolmentService::class)
            ->adminAssign($stored, $this->createPaidIstOnEvent($app, $event, 'keeps-enrolment'));

        $preview = $this->getService($app, ProgrammeImportService::class)->apply(
            $event,
            self::HEADER . "\n" . $this->validRow([0 => (string)$stored->id, 7 => '']),
            $this->createAdminUser($app, UserRole::ProgrammeAdmin),
        );

        self::assertSame([], $this->problemsOf($preview));
        self::assertCount(1, $preview->updates);
        self::assertSame([['capacity', '10', '']], $this->changesOf($preview->updates[0]));
        $reloaded = $this->getService($app, ProgrammeRepository::class)->getActiveById($stored->id, $event);
        self::assertNull($reloaded->capacity);
        self::assertCount(
            1,
            $this->getService($app, ProgrammeEnrolmentRepository::class)->findActiveForProgramme($reloaded),
        );
    }

    public function testExportThenImportOfAnOpenProgrammeReportsNoChange(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'Vapro');
        $this->createProgramme($app, 'Otevřený', $section, capacity: null);

        $exported = $this->getService($app, ExportService::class)->programmeListToCSV($event);
        $preview = $this->getService($app, ProgrammeImportService::class)
            ->preview($event, $this->toClipboard($exported));

        self::assertSame('', $exported[1][7]);
        self::assertSame([], $this->problemsOf($preview));
        self::assertSame(1, $preview->unchangedCount);
        self::assertSame([], $preview->updates);
        self::assertSame([], $preview->creates);
    }

    public function testZeroAndTextCapacityAreStillInvalid(): void
    {
        $app = $this->getTestApp();
        $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');

        $preview = $this->preview(
            $app,
            $this->validRow([7 => '0']),
            $this->validRow([1 => 'Jiné', 7 => 'abc']),
        );

        self::assertSame([[2, 'invalidCapacity', '0'], [3, 'invalidCapacity', 'abc']], $this->problemsOf($preview));
        self::assertFalse($preview->canApply());
    }

    public function testDownloadedListPastedBackIsUnchanged(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'Vapro');
        $section->description = '1. blok';
        $this->getService($app, ProgrammeSectionRepository::class)->persist($section);
        $this->createProgramme(
            $app,
            ' Koncert ',
            $section,
            'Skála',
            roles: [ParticipantRole::PatrolParticipant, ParticipantRole::PatrolLeader],
            description: "  řádek 1\r\nřádek 2 \"citát\"  \r\n",
            isAutoenrolled: true,
        );
        $this->createProgramme($app, 'Bez všeho', $section, roles: [], description: '- odrážka');

        $preview = $this->getService($app, ProgrammeImportService::class)->preview(
            $event,
            $this->toClipboard($this->getService($app, ExportService::class)->programmeListToCSV($event)),
        );

        self::assertSame([], $this->problemsOf($preview));
        self::assertSame(2, $preview->unchangedCount);
        self::assertSame([], $preview->updates);
        self::assertSame([], $preview->creates);
    }

    public function testRowWithSeveralProblemsReportsEach(): void
    {
        $app = $this->getTestApp();
        $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');

        $preview = $this->preview($app, $this->validRow([3 => 'Neexistuje', 5 => 'zítra']));

        self::assertSame([[2, 'invalidStart', 'zítra']], $this->problemsOf($preview));
        self::assertSame([['Neexistuje', [[2, 'Lezení']]]], $this->missingSectionsOf($preview));
    }

    public function testMissingSectionIsListedOnceWithEveryRowUsingIt(): void
    {
        $app = $this->getTestApp();

        $preview = $this->preview(
            $app,
            $this->validRow([1 => 'Oheň', 3 => 'Živly']),
            $this->validRow([1 => 'Země', 3 => 'Živly']),
            $this->validRow([1 => 'Ráno', 3 => 'Neděle ráno']),
            $this->validRow([1 => 'Voda', 3 => 'Živly']),
            $this->validRow([1 => 'Dvojka', 3 => '2']),
        );

        self::assertSame(
            [
                ['Živly', [[2, 'Oheň'], [3, 'Země'], [5, 'Voda']]],
                ['Neděle ráno', [[4, 'Ráno']]],
                ['2', [[6, 'Dvojka']]],
            ],
            $this->missingSectionsOf($preview),
        );
        self::assertSame([], $this->problemsOf($preview));
        self::assertFalse($preview->canApply());
        self::assertSame([], $preview->creates);
    }

    public function testStoredSectionNameWithTrailingSpaceIsNotMatchedByTheTrimmedCell(): void
    {
        $app = $this->getTestApp();
        $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Živly ');

        $preview = $this->preview($app, $this->validRow([3 => 'Živly']));

        self::assertSame([['Živly', [[2, 'Lezení']]]], $this->missingSectionsOf($preview));
        self::assertSame([], $preview->creates);
    }

    public function testEmptySectionCellIsARowProblem(): void
    {
        $app = $this->getTestApp();

        $preview = $this->preview($app, $this->validRow([3 => '']));

        self::assertSame([[2, 'emptySection', '']], $this->problemsOf($preview));
        self::assertSame([], $preview->missingSections);
        self::assertSame([], $preview->creates);
    }

    public function testRowWithMissingSectionAndBadDateIsInBoth(): void
    {
        $app = $this->getTestApp();

        $preview = $this->preview($app, $this->validRow([1 => 'Oheň', 3 => 'Živly', 5 => 'nope']));

        self::assertSame([['Živly', [[2, 'Oheň']]]], $this->missingSectionsOf($preview));
        self::assertSame([[2, 'invalidStart', 'nope']], $this->problemsOf($preview));
    }

    public function testSectionCellIsTrimmedButCaseSensitive(): void
    {
        $app = $this->getTestApp();
        $section = $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Živly');

        $preview = $this->preview(
            $app,
            $this->validRow([1 => 'A', 3 => ' Živly ']),
            $this->validRow([1 => 'B', 3 => 'živly']),
        );

        self::assertSame($section->id, $preview->creates[0]->values->section->id);
        self::assertSame([['živly', [[3, 'B']]]], $this->missingSectionsOf($preview));
    }

    public function testSectionDescriptionDoesNotTakePartInMatching(): void
    {
        $app = $this->getTestApp();
        $section = $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Živly');
        $section->description = 'odpoledne';
        $this->getService($app, ProgrammeSectionRepository::class)->persist($section);

        $preview = $this->preview(
            $app,
            $this->validRow([1 => 'A', 3 => 'Živly']),
            $this->validRow([1 => 'B', 3 => 'Živly (odpoledne)']),
        );

        self::assertSame($section->id, $preview->creates[0]->values->section->id);
        self::assertSame([['Živly (odpoledne)', [[3, 'B']]]], $this->missingSectionsOf($preview));
    }

    public function testApplyWritesUpdatesCreatesAndNewPlaceOnceAndSkipsUnchanged(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $edited = $this->createProgramme($app, 'Lezení', $section);
        $same = $this->createProgramme($app, 'Plavání', $section, null, '2027-05-20 12:00', '2027-05-20 14:00');
        $this->createProgramme($app, 'Střelba', $section, null, '2027-05-21 12:00', '2027-05-21 14:00');
        $user = $this->createAdminUser($app, UserRole::ProgrammeAdmin);
        $queries = $this->attachQueryCounter($app);

        $result = $this->getService($app, ProgrammeImportService::class)->apply($event, implode("\n", [
            self::HEADER,
            $this->validRow([0 => (string)$edited->id, 4 => 'Nové místo', 7 => '25']),
            $this->validRow([
                0 => (string)$same->id,
                1 => 'Plavání',
                4 => '',
                5 => '2027-05-20 12:00',
                6 => '2027-05-20 14:00',
            ]),
            $this->validRow([1 => 'Lukostřelba', 4 => 'Nové místo', 8 => '1', 9 => 'pp,pl']),
        ]), $user);

        self::assertSame([], $this->problemsOf($result));
        self::assertSame([1, 1, 1], [count($result->creates), count($result->updates), $result->unchangedCount]);
        self::assertCount(1, $this->queriesStartingWith($queries, 'UPDATE [programme] '));
        self::assertCount(1, $this->queriesStartingWith($queries, 'INSERT INTO [programme] '));
        self::assertCount(1, $this->queriesStartingWith($queries, 'INSERT INTO [programme_place] '));
        $programmeRepository = $this->getService($app, ProgrammeRepository::class);
        $reloaded = $programmeRepository->getActiveById($edited->id, $event);
        self::assertSame(25, $reloaded->capacity);
        self::assertSame('Nové místo', $reloaded->getPlaceName());
        $created = array_values(array_filter(
            $programmeRepository->findActiveForEvent($event),
            static fn (Programme $programme): bool => $programme->name === 'Lukostřelba',
        ));
        self::assertCount(1, $created);
        self::assertSame($reloaded->programmePlace?->id, $created[0]->programmePlace?->id);
        self::assertTrue($created[0]->isAutoenrolled);
        self::assertSame([ParticipantRole::PatrolLeader, ParticipantRole::PatrolParticipant], $created[0]->roles);
        self::assertCount(4, $programmeRepository->findActiveForEvent($event));
        self::assertSame(
            [['createdCount' => 1, 'updatedCount' => 1, 'userId' => $user->id]],
            $this->getLoggedContexts('Applied programme import'),
        );
    }

    public function testApplyWithAnyProblemWritesNothing(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $edited = $this->createProgramme($app, 'Lezení', $section, 'Skála');
        $user = $this->createAdminUser($app, UserRole::ProgrammeAdmin);
        $queries = $this->attachQueryCounter($app);

        $result = $this->getService($app, ProgrammeImportService::class)->apply($event, implode("\n", [
            self::HEADER,
            $this->validRow([0 => (string)$edited->id, 7 => '25']),
            $this->validRow([1 => 'Plavání', 4 => 'Nové místo']),
            $this->validRow([1 => 'Střelba', 7 => '0']),
        ]), $user);

        self::assertSame([[4, 'invalidCapacity', '0']], $this->problemsOf($result));
        self::assertSame([], $this->queriesStartingWith($queries, 'INSERT'));
        self::assertSame([], $this->queriesStartingWith($queries, 'UPDATE'));
        self::assertSame(
            10,
            $this->getService($app, ProgrammeRepository::class)->getActiveById($edited->id, $event)->capacity,
        );
        self::assertSame([], $this->getLoggedContexts('Applied programme import'));
    }

    public function testApplyRollsBackEverythingWhenAWriteFails(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $edited = $this->createProgramme($app, 'Lezení', $section, 'Skála');
        $programmeInserts = 0;
        $this->getService($app, Connection::class)->onEvent[] = static function (DibiEvent $dibiEvent) use (
            &$programmeInserts,
        ): void {
            if (
                ($dibiEvent->type & DibiEvent::QUERY) !== 0
                && str_starts_with($dibiEvent->sql, 'INSERT INTO [programme] ')
                && ++$programmeInserts === 2
            ) {
                throw new RuntimeException('simulated failure');
            }
        };

        try {
            $this->getService($app, ProgrammeImportService::class)->apply($event, implode("\n", [
                self::HEADER,
                $this->validRow([0 => (string)$edited->id, 7 => '25']),
                $this->validRow([1 => 'Plavání', 4 => 'Nové místo']),
                $this->validRow([1 => 'Střelba', 4 => 'Nové místo']),
            ]), $this->createAdminUser($app, UserRole::ProgrammeAdmin));
            self::fail('apply did not fail');
        } catch (RuntimeException $exception) {
            self::assertSame('simulated failure', $exception->getMessage());
        }

        $programmeRepository = $this->getService($app, ProgrammeRepository::class);
        self::assertSame(10, $programmeRepository->getActiveById($edited->id, $event)->capacity);
        self::assertCount(1, $programmeRepository->findActiveForEvent($event));
        self::assertNull(
            $this->getService($app, ProgrammePlaceRepository::class)->findForEventByName($event, 'Nové místo'),
        );
        self::assertSame([], $this->getLoggedContexts('Applied programme import'));
    }

    public function testApplyingTheSamePasteTwiceCreatesNothingTheSecondTime(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $service = $this->getService($app, ProgrammeImportService::class);
        $user = $this->createAdminUser($app, UserRole::ProgrammeAdmin);
        $pasted = self::HEADER . "\n" . $this->validRow();

        $service->apply($event, $pasted, $user);
        $second = $service->apply($event, $pasted, $user);

        $programmes = $this->getService($app, ProgrammeRepository::class)->findActiveForEvent($event);
        self::assertCount(1, $programmes);
        self::assertSame([[2, 'alreadyExists', '#' . $programmes[0]->id]], $this->problemsOf($second));
    }

    public function testApplyStoresEmptyCellsAsEmptyValuesInAppTimeZone(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $programme = $this->createProgramme($app, 'Lezení', $section, 'Skála');

        $this->getService($app, ProgrammeImportService::class)->apply(
            $event,
            self::HEADER . "\n" . $this->validRow([
                0 => (string)$programme->id,
                2 => '',
                4 => '',
                5 => '19.5.2027 11:00',
                9 => '',
            ]),
            $this->createAdminUser($app, UserRole::ProgrammeAdmin),
        );

        $reloaded = $this->getService($app, ProgrammeRepository::class)->getActiveById($programme->id, $event);
        self::assertSame('', $reloaded->description);
        self::assertNull($reloaded->programmePlace);
        self::assertSame([], $reloaded->roles);
        self::assertSame(
            DateTimeUtils::getDateTime('2027-05-19 11:00')->getTimestamp(),
            $reloaded->start->getTimestamp(),
        );
    }

    public function testIdlessRowEqualToAProgrammeThisPasteRenamesIsARowError(): void
    {
        $app = $this->getTestApp();
        $section = $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');
        $stored = $this->createProgramme($app, 'A', $section);

        $preview = $this->preview(
            $app,
            $this->validRow([0 => (string)$stored->id, 1 => 'B', 4 => '']),
            $this->validRow([1 => 'B', 4 => '']),
        );

        self::assertSame([[3, 'alreadyExists', '#' . $stored->id]], $this->problemsOf($preview));
    }

    public function testIdlessRowEqualToTheOldValuesOfAProgrammeThisPasteMovesAwayIsACreate(): void
    {
        $app = $this->getTestApp();
        $section = $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'Hry');
        $stored = $this->createProgramme($app, 'A', $section);

        $preview = $this->preview(
            $app,
            $this->validRow([1 => 'A', 4 => '']),
            $this->validRow([0 => (string)$stored->id, 1 => 'B', 4 => '']),
        );

        self::assertSame([], $this->problemsOf($preview));
        self::assertCount(1, $preview->creates);
        self::assertCount(1, $preview->updates);
    }

    public function testApplyWithNothingToDoWritesNothingAndLogsNothing(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $stored = $this->createProgramme($app, 'Lezení', $section, 'Skála');
        $user = $this->createAdminUser($app, UserRole::ProgrammeAdmin);
        $queries = $this->attachQueryCounter($app);

        $result = $this->getService($app, ProgrammeImportService::class)->apply($event, implode("\n", [
            self::HEADER,
            $this->validRow([0 => (string)$stored->id]),
        ]), $user);

        self::assertFalse($result->canApply());
        self::assertSame(1, $result->unchangedCount);
        self::assertSame([], $this->queriesStartingWith($queries, 'INSERT'));
        self::assertSame([], $this->queriesStartingWith($queries, 'UPDATE'));
        self::assertSame([], $this->queriesStartingWith($queries, 'BEGIN'));
        self::assertSame([], $this->getLoggedContexts('Applied programme import'));
    }

    /**
     * @param ArrayObject<int, string> $queries
     * @return list<string>
     */
    private function queriesStartingWith(ArrayObject $queries, string $prefix): array
    {
        return array_values(array_filter(
            $queries->getArrayCopy(),
            static fn (string $sql): bool => str_starts_with($sql, $prefix),
        ));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function getEvent(App $app): Event
    {
        return $this->getService($app, EventRepository::class)->getOneBy(['slug' => 'test-event-slug']);
    }

    /**
     * @param App<ContainerInterface> $app
     * @param array<string, int> $prices
     */
    private function createPricedProgramme(App $app, Event $event, array $prices): Programme
    {
        return $this->getService($app, ProgrammeService::class)->createProgramme(
            $event,
            new ProgrammeData(
                'Placené lezení',
                'popis',
                DateTimeUtils::getDateTime('2027-05-19 12:00'),
                DateTimeUtils::getDateTime('2027-05-19 14:00'),
                10,
                false,
                [ParticipantRole::Ist, ParticipantRole::Guest],
                [],
                $this->createProgrammeSection($app->getContainer(), $event, 'Hry'),
                null,
                $prices,
            ),
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function preview(App $app, string ...$rows): ProgrammeImportPreview
    {
        return $this->getService($app, ProgrammeImportService::class)
            ->preview($this->getEvent($app), implode("\n", [self::HEADER, ...$rows]));
    }

    private function row(string ...$cells): string
    {
        return implode("\t", $cells);
    }

    /**
     * @param array<int, string> $overrides cell index => value
     */
    private function validRow(array $overrides = []): string
    {
        return $this->row(...array_replace(self::VALID_CELLS, $overrides));
    }

    /**
     * @return list<array{int, string, string}>
     */
    private function problemsOf(ProgrammeImportPreview $preview): array
    {
        return array_map(
            static fn (ProgrammeImportProblem $problem): array => [
                $problem->rowNumber,
                $problem->type->value,
                $problem->value,
            ],
            $preview->problems,
        );
    }

    /**
     * @return list<array{string, list<array{int, string}>}>
     */
    private function missingSectionsOf(ProgrammeImportPreview $preview): array
    {
        return array_map(
            static fn (ProgrammeImportMissingSection $missing): array => [
                $missing->name,
                array_map(
                    static fn (ProgrammeImportMissingSectionRow $row): array => [$row->rowNumber, $row->programmeName],
                    $missing->rows,
                ),
            ],
            $preview->missingSections,
        );
    }

    /**
     * @return list<array{string, string, string}>
     */
    private function changesOf(ProgrammeImportRow $row): array
    {
        return array_map(
            static fn (ProgrammeImportChange $change): array => [$change->field, $change->old, $change->new],
            $row->changes,
        );
    }

    /**
     * @param App<ContainerInterface> $app
     * @param list<ParticipantRole> $roles
     * @param list<string> $subcamps
     */
    private function createProgramme(
        App $app,
        string $name,
        ProgrammeSection $section,
        ?string $placeName = null,
        string $start = '2027-05-19 12:00',
        string $end = '2027-05-19 14:00',
        array $roles = [ParticipantRole::PatrolLeader, ParticipantRole::PatrolParticipant],
        string $description = 'popis',
        ?int $capacity = 10,
        bool $isAutoenrolled = false,
        array $subcamps = [],
    ): Programme {
        $place = $placeName === null
            ? null
            : $this->getService($app, ProgrammePlaceService::class)->findOrCreateByName($section->event, $placeName);

        return $this->getService($app, ProgrammeService::class)->createProgramme(
            $section->event,
            new ProgrammeData(
                $name,
                $description,
                DateTimeUtils::getDateTime($start),
                DateTimeUtils::getDateTime($end),
                $capacity,
                $isAutoenrolled,
                $roles,
                $subcamps,
                $section,
                $place,
                [],
            ),
        );
    }

    /**
     * @param list<list<string>> $rows
     */
    private function toClipboard(array $rows): string
    {
        return implode("\n", array_map(
            static fn (array $cells): string => implode("\t", array_map(
                static fn (string $cell): string => preg_match('/[\t\n]/', $cell) === 1
                    ? '"' . str_replace('"', '""', $cell) . '"'
                    : $cell,
                $cells,
            )),
            $rows,
        ));
    }
}
