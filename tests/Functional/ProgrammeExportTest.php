<?php

declare(strict_types=1);

namespace Tests\Functional;

use ArrayObject;
use DateTimeZone;
use DI\Container;
use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Event\EventScope;
use kissj\Export\ExportService;
use kissj\Participant\Ist\IstRepository;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantRole;
use kissj\PdfGenerator\PdfGenerator;
use kissj\Programme\Import\ProgrammeListRow;
use kissj\Programme\Place\ProgrammePlaceService;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeData;
use kissj\Programme\ProgrammeEnrolment;
use kissj\Programme\ProgrammeEnrolmentRepository;
use kissj\Programme\ProgrammeEnrolmentService;
use kissj\Programme\ProgrammeRepository;
use kissj\Programme\ProgrammeSection;
use kissj\Programme\ProgrammeSectionRepository;
use kissj\Programme\ProgrammeService;
use kissj\User\User;
use kissj\User\UserRepository;
use kissj\User\UserRole;
use kissj\User\UserService;
use kissj\User\UserStatus;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class ProgrammeExportTest extends AppTestCase
{
    private const string TEST_EVENT_SLUG = 'test-event-slug';

    public function testAttendanceHtmlListsParticipantsAndSkipsAutoenrolled(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $pdfGenerator = $this->getService($app, PdfGenerator::class);
        $programmeRepository = $this->getService($app, ProgrammeRepository::class);
        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);
        $eventRepository = $this->getService($app, EventRepository::class);
        $event = $eventRepository->getOneBy(['slug' => 'test-event-slug']);

        $workshop = $this->createProgramme($app, 'print workshop', null, 5);
        $this->createProgramme($app, 'print ceremony', null, 1, '2099-06-05 08:00', '2099-06-05 09:00', null, true);
        $ist = $this->createPaidIstWithEmail($app, 'print-ist@example.com');
        $ist->firstName = 'Printed';
        $ist->lastName = 'Person';
        $this->getService($app, IstRepository::class)->persist($ist);
        $service->enrol($ist, $workshop->id);

        $sheets = [];
        foreach ($programmeRepository->findActiveForEvent($event) as $programme) {
            if ($programme->isAutoenrolled) {
                continue;
            }
            $sheets[] = [
                'programme' => $programme,
                'enrolments' => $enrolmentRepository->findActiveForProgramme($programme),
            ];
        }
        $html = $pdfGenerator->buildProgrammeAttendanceHtml($event, $sheets);

        self::assertStringContainsString('print workshop', $html);
        self::assertStringContainsString('Printed Person', $html);
        self::assertStringNotContainsString('print ceremony', $html);
    }

    public function testAttendanceHeadingOfAnOpenProgrammeShowsOnlyTheCount(): void
    {
        $app = $this->getTestApp();
        $event = $this->getService($app, EventRepository::class)->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $programme = $this->createProgramme($app, 'open heading', null, null);
        $this->getService($app, ProgrammeEnrolmentService::class)
            ->adminAssign($programme, $this->createPaidIstWithEmail($app, 'open-heading@example.com'));

        $html = $this->getService($app, PdfGenerator::class)->buildProgrammeAttendanceHtml($event, [[
            'programme' => $programme,
            'enrolments' => $this->getService($app, ProgrammeEnrolmentRepository::class)
                ->findActiveForProgramme($programme),
        ]]);

        self::assertStringContainsString('<p>1</p>', $html);
        self::assertStringNotContainsString('1/', $html);
    }

    public function testBulkPrintLeavesOutOpenProgrammesWithoutEnrolments(): void
    {
        $app = $this->getTestApp();
        $event = $this->getService($app, EventRepository::class)->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $this->createProgramme($app, 'open and empty', null, null);
        $openAssigned = $this->createProgramme($app, 'open with an assigned participant', null, null);
        $this->createProgramme($app, 'limited and empty', null, 5);
        $this->createProgramme($app, 'autoenrolled', null, 5, isAutoenrolled: true);
        $this->getService($app, ProgrammeEnrolmentService::class)
            ->adminAssign($openAssigned, $this->createPaidIstWithEmail($app, 'open-assigned@example.com'));

        self::assertSame(
            ['limited and empty' => 0, 'open with an assigned participant' => 1],
            $this->printedEnrolmentCounts($app, $event, '/admin/export/programmes-print'),
        );
    }

    public function testPrintOfOneProgrammeKeepsAnOpenProgrammeWithoutEnrolments(): void
    {
        $app = $this->getTestApp();
        $event = $this->getService($app, EventRepository::class)->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $open = $this->createProgramme($app, 'open and empty', null, null);

        self::assertSame(
            ['open and empty' => 0],
            $this->printedEnrolmentCounts($app, $event, '/admin/programmes/' . $open->id . '/print'),
        );
    }

    public function testProgrammeCsvContainsActiveEnrolmentsOnly(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $exportService = $this->getService($app, ExportService::class);
        $eventRepository = $this->getService($app, EventRepository::class);
        $event = $eventRepository->getOneBy(['slug' => 'test-event-slug']);

        $workshops = $this->createProgrammeSection($app->getContainer(), $event, 'workshops', true);
        $workshop = $this->createProgramme($app, 'csv workshop', $workshops, 5);
        $this->createProgramme($app, 'csv ceremony', null, 1, '2099-06-05 08:00', '2099-06-05 09:00', null, true);
        $active = $this->createPaidIstWithEmail($app, 'csv-active@example.com');
        $gone = $this->createPaidIstWithEmail($app, 'csv-gone@example.com');
        $service->enrol($active, $workshop->id);
        $service->enrol($gone, $workshop->id);
        $service->withdraw($gone, $workshop->id);

        $rows = $exportService->programmeEnrolmentsToCSV($event, $this->createAdminUser($app));

        self::assertCount(2, $rows); // header + 1 active enrolment
        self::assertSame('section', $rows[0][1]);
        self::assertSame('csv workshop', $rows[1][0]);
        self::assertSame('workshops', $rows[1][1]);
        self::assertStringContainsString('csv-active@example.com', implode(',', $rows[1]));
        self::assertStringNotContainsString('csv-gone@example.com', (string)json_encode($rows));
        self::assertStringNotContainsString('csv ceremony', (string)json_encode($rows));
    }

    public function testProgrammeCsvOmitsEmailColumnForProgrammeAdmin(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $event = $this->getService($app, EventRepository::class)->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $workshop = $this->createProgramme($app, 'no email workshop', null, 5);
        $this->getService($app, ProgrammeEnrolmentService::class)
            ->enrol($this->createPaidIstWithEmail($app, 'csv-hidden@example.com'), $workshop->id);

        $rows = $this->getService($app, ExportService::class)
            ->programmeEnrolmentsToCSV($event, $this->createAdminUser($app, UserRole::ProgrammeAdmin));

        self::assertSame(
            [
                'programme',
                'section',
                'start',
                'end',
                'place',
                'subcamps',
                'participant',
                'role',
                'subcamp',
                'enrolled at',
            ],
            $rows[0],
        );
        self::assertCount(10, $rows[1]);
        self::assertSame('ist', $rows[1][7]);
        self::assertSame('', $rows[1][8]);
        self::assertStringNotContainsString('csv-hidden@example.com', (string)json_encode($rows));
    }

    public function testProgrammeListRowsUseTheImportFormat(): void
    {
        $app = $this->getTestApp();
        $eventRepository = $this->getService($app, EventRepository::class);
        $event = $eventRepository->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'Vapro');
        $section->description = '1. blok';
        $this->getService($app, ProgrammeSectionRepository::class)->persist($section);
        $programmeService = $this->getService($app, ProgrammeService::class);
        $concert = $programmeService->createProgramme($event, new ProgrammeData(
            ' Koncert ',
            "  první\r\ndruhý  \r\n",
            DateTimeUtils::getDateTime('2027-05-19 12:00')->setTimezone(new DateTimeZone('UTC')),
            DateTimeUtils::getDateTime('2027-05-19 14:00'),
            10,
            true,
            [ParticipantRole::PatrolParticipant, ParticipantRole::PatrolLeader],
            ['orange', 'green'],
            $section,
            $this->getService($app, ProgrammePlaceService::class)->findOrCreateByName($event, 'Skála'),
            [],
        ));
        $plain = $programmeService->createProgramme($event, new ProgrammeData(
            'Bez místa',
            '',
            DateTimeUtils::getDateTime('2027-05-20 08:00'),
            DateTimeUtils::getDateTime('2027-05-20 09:30'),
            1,
            false,
            [],
            [],
            $section,
            null,
            [],
        ));
        $programmeService->deleteProgramme($this->createProgramme($app, 'smazaný', $section, 5));
        $otherEvent = $this->getTestSlugEvent($eventRepository);
        $programmeService->createProgramme($otherEvent, new ProgrammeData(
            'cizí',
            '',
            DateTimeUtils::getDateTime('2027-05-20 08:00'),
            DateTimeUtils::getDateTime('2027-05-20 09:30'),
            1,
            false,
            [],
            [],
            $this->createProgrammeSection($app->getContainer(), $otherEvent, 'Vapro'),
            null,
            [],
        ));

        self::assertSame(
            [
                ProgrammeListRow::HEADER,
                [
                    (string)$concert->id, 'Koncert', "první\ndruhý", 'Vapro', 'Skála',
                    '2027-05-19 12:00', '2027-05-19 14:00', '10', '1', 'pl,pp', 'orange,green',
                ],
                [
                    (string)$plain->id, 'Bez místa', '', 'Vapro', '',
                    '2027-05-20 08:00', '2027-05-20 09:30', '1', '0', '', '',
                ],
            ],
            $this->getService($app, ExportService::class)->programmeListToCSV($event),
        );
    }

    public function testProgrammeCsvKeepsEmailColumnForTopAdmin(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $event = $this->getService($app, EventRepository::class)->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $workshop = $this->createProgramme($app, 'email workshop', null, 5);
        $this->getService($app, ProgrammeEnrolmentService::class)
            ->enrol($this->createPaidIstWithEmail($app, 'csv-shown@example.com'), $workshop->id);

        $rows = $this->getService($app, ExportService::class)
            ->programmeEnrolmentsToCSV($event, $this->createAdminUser($app));

        self::assertSame(
            [
                'programme',
                'section',
                'start',
                'end',
                'place',
                'subcamps',
                'participant',
                'email',
                'role',
                'subcamp',
                'enrolled at',
            ],
            $rows[0],
        );
        self::assertSame('csv-shown@example.com', $rows[1][7]);
    }

    public function testSectionDescriptionIsNotPartOfTheSectionNameInCsvAndAttendance(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $event = $this->getService($app, EventRepository::class)->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'Vapro');
        $section->description = '1. blok';
        $this->getService($app, ProgrammeSectionRepository::class)->persist($section);
        $programme = $this->createProgramme($app, 'described workshop', $section, 5);
        $service->enrol($this->createPaidIstWithEmail($app, 'csv-sub@example.com'), $programme->id);

        $rows = $this->getService($app, ExportService::class)->programmeEnrolmentsToCSV(
            $event,
            $this->createAdminUser($app),
        );
        $html = $this->getService($app, PdfGenerator::class)->buildProgrammeAttendanceHtml($event, [[
            'programme' => $programme,
            'enrolments' => $this->getService($app, ProgrammeEnrolmentRepository::class)
                ->findActiveForProgramme($programme),
        ]]);

        self::assertSame(['described workshop', 'Vapro'], array_slice($rows[1], 0, 2));
        self::assertStringContainsString('(Vapro)', $html);
        self::assertStringNotContainsString('1. blok', $html);
    }

    public function testAttendanceHeadingShowsSubcampLimit(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $this->getService($app, EventScope::class)->apply($event, '');
        $programme = new Programme();
        $programme->name = 'Služba';
        $programme->description = 'description';
        $programme->programmePlace = null;
        $programme->start = DateTimeUtils::getDateTime('2099-06-05 10:00');
        $programme->end = DateTimeUtils::getDateTime('2099-06-05 12:00');
        $programme->capacity = 5;
        $programme->isAutoenrolled = false;
        $programme->event = $event;
        $programme->section = $this->createProgrammeSection($app->getContainer(), $event);
        $programme->roles = [ParticipantRole::Ist];
        $programme->subcamps = ['orange'];
        $this->getService($app, ProgrammeRepository::class)->persist($programme);

        $html = $this->getService($app, PdfGenerator::class)
            ->buildProgrammeAttendanceHtml($event, [['programme' => $programme, 'enrolments' => []]]);

        self::assertStringContainsString('Služba (Oranžový)', $html);
    }

    public function testProgrammeCsvShowsProgrammeLimitAndParticipantSubcamp(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $this->getService($app, EventScope::class)->apply($event, '');
        $leader = $this->createParticipantWithRole($app->getContainer(), 'tl', $event);
        $member = $this->createParticipantWithRole($app->getContainer(), 'tp', $event);
        $this->tieToTroop($app, $member, $leader);
        $freshLeader = $this->getFreshParticipant($app, $leader);
        $freshLeader->subcamp = 'orange';
        $this->getService($app, ParticipantRepository::class)->persist($freshLeader);
        $programme = new Programme();
        $programme->name = 'Subcamp programme';
        $programme->description = 'description';
        $programme->programmePlace = null;
        $programme->start = DateTimeUtils::getDateTime('2099-06-05 10:00');
        $programme->end = DateTimeUtils::getDateTime('2099-06-05 12:00');
        $programme->capacity = 5;
        $programme->isAutoenrolled = false;
        $programme->event = $event;
        $programme->section = $this->createProgrammeSection($app->getContainer(), $event);
        $programme->roles = [ParticipantRole::TroopParticipant];
        $programme->subcamps = ['orange', 'green'];
        $this->getService($app, ProgrammeRepository::class)->persist($programme);
        $enrolment = new ProgrammeEnrolment();
        $enrolment->programme = $programme;
        $enrolment->participant = $this->getFreshParticipant($app, $member);
        $this->getService($app, ProgrammeEnrolmentRepository::class)->persist($enrolment);

        $rows = $this->getService($app, ExportService::class)
            ->programmeEnrolmentsToCSV($event, $this->createAdminUser($app));

        self::assertSame(
            'programme,section,start,end,place,subcamps,participant,email,role,subcamp,enrolled at',
            implode(',', $rows[0]),
        );
        self::assertCount(2, $rows);
        self::assertSame('Oranžový, Zelený', $rows[1][5]);
        self::assertSame('tp', $rows[1][8]);
        self::assertSame('Oranžový', $rows[1][9]);
    }

    public function testGroupedActiveEnrolmentsExcludeSoftDeletedAndForeignProgrammes(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);
        $eventRepository = $this->getService($app, EventRepository::class);
        $event = $eventRepository->getOneBy(['slug' => 'test-event-slug']);

        $workshop = $this->createProgramme($app, 'grouped workshop', null, 5);
        $empty = $this->createProgramme($app, 'grouped empty', null, 5);
        $active = $this->createPaidIstWithEmail($app, 'grouped-active@example.com');
        $gone = $this->createPaidIstWithEmail($app, 'grouped-gone@example.com');
        $service->enrol($active, $workshop->id);
        $service->enrol($gone, $workshop->id);
        $service->withdraw($gone, $workshop->id);

        $grouped = $enrolmentRepository->findActiveForEventGroupedByProgramme($event);

        // exactly the one active enrolment under its programme, soft-deleted one excluded
        self::assertArrayHasKey($workshop->id, $grouped);
        self::assertCount(1, $grouped[$workshop->id]);
        self::assertSame($active->id, $grouped[$workshop->id][0]->participant->id);
        // a programme with no active enrolments is absent from the grouping
        self::assertArrayNotHasKey($empty->id, $grouped);
    }

    public function testProgrammeCsvQueryCountDoesNotGrowWithEnrolments(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $exportService = $this->getService($app, ExportService::class);
        $event = $this->getService($app, EventRepository::class)->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $queryCounter = $this->attachQueryCounter($app);
        $workshop = $this->createProgramme(
            $app,
            'batch workshop',
            null,
            10,
            roles: [ParticipantRole::Ist, ParticipantRole::PatrolParticipant],
        );

        foreach (['batch-1', 'batch-2'] as $name) {
            $service->enrol(
                $this->createPaidIstWithEmail($app, $name . '@example.com'),
                $workshop->id,
            );
        }
        $service->enrol(
            $this->createPatrolMemberOnEvent($app, $event, 'batch-member-1'),
            $workshop->id,
        );
        $admin = $this->createAdminUser($app);
        $countBefore = $queryCounter->count();
        $rowsInFirstBatch = $exportService->programmeEnrolmentsToCSV($event, $admin);
        $queriesForFirstBatch = $queryCounter->count() - $countBefore;

        foreach (['batch-3', 'batch-4', 'batch-5', 'batch-6'] as $name) {
            $service->enrol(
                $this->createPaidIstWithEmail($app, $name . '@example.com'),
                $workshop->id,
            );
        }
        $service->enrol(
            $this->createPatrolMemberOnEvent($app, $event, 'batch-member-2'),
            $workshop->id,
        );
        $countBefore = $queryCounter->count();
        $rowsInSecondBatch = $exportService->programmeEnrolmentsToCSV($event, $admin);
        $queriesForSecondBatch = $queryCounter->count() - $countBefore;

        self::assertCount(4, $rowsInFirstBatch);
        self::assertCount(9, $rowsInSecondBatch);
        self::assertSame($queriesForFirstBatch, $queriesForSecondBatch);
    }

    /**
     * @param App<ContainerInterface> $app
     * @return array<string, int> programme name => number of printed enrolments
     */
    private function printedEnrolmentCounts(App $app, Event $event, string $path): array
    {
        $app = $this->loginAdminForEvent($app, $event);
        /** @var ArrayObject<string, int> $counts */
        $counts = new ArrayObject();
        $pdfGenerator = $this->createMock(PdfGenerator::class);
        $pdfGenerator->expects(self::once())->method('generateProgrammeAttendance')->willReturnCallback(
            static function (Event $printedEvent, array $sheets) use ($counts): string {
                /** @var list<array{programme: Programme, enrolments: list<ProgrammeEnrolment>}> $sheets */
                foreach ($sheets as $sheet) {
                    $counts[$sheet['programme']->name] = count($sheet['enrolments']);
                }

                return 'pdf';
            },
        );
        $container = $app->getContainer();
        self::assertInstanceOf(Container::class, $container);
        $container->set(PdfGenerator::class, $pdfGenerator);

        $response = $app->handle($this->createRequest('/v2/event/' . $event->slug . $path));

        self::assertSame(200, $response->getStatusCode());
        $counts->ksort();

        return $counts->getArrayCopy();
    }

    /**
     * @param App<ContainerInterface> $app
     * @param list<ParticipantRole>|null $roles
     */
    private function createProgramme(
        App $app,
        string $name,
        ?ProgrammeSection $section,
        ?int $capacity,
        string $start = '2099-06-05 10:00',
        string $end = '2099-06-05 12:00',
        ?array $roles = null,
        bool $isAutoenrolled = false,
    ): Programme {
        $programmeRepository = $this->getService($app, ProgrammeRepository::class);
        $eventRepository = $this->getService($app, EventRepository::class);

        $programme = new Programme();
        $programme->name = $name;
        $programme->description = 'description';
        $programme->programmePlace = null;
        $programme->start = DateTimeUtils::getDateTime($start);
        $programme->end = DateTimeUtils::getDateTime($end);
        $programme->capacity = $capacity;
        $programme->isAutoenrolled = $isAutoenrolled;
        $programme->event = $eventRepository->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $programme->section = $section
            ?? $this->createProgrammeSection($app->getContainer(), $programme->event);
        $programme->roles = $roles
            ?? [ParticipantRole::Ist, ParticipantRole::TroopLeader, ParticipantRole::TroopParticipant];
        $programme->subcamps = [];
        $programmeRepository->persist($programme);

        return $programme;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createPaidIstWithEmail(App $app, string $email): Participant
    {
        $user = $this->registerUser($app, $email);
        $userService = $this->getService($app, UserService::class);
        $participant = $userService->createParticipantSetRole($user, 'ist');

        $userRepository = $this->getService($app, UserRepository::class);
        $user = $userRepository->get($user->id);
        $user->status = UserStatus::Paid;
        $userRepository->persist($user);

        return $participant;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function registerUser(App $app, string $email): User
    {
        $userService = $this->getService($app, UserService::class);
        $eventRepository = $this->getService($app, EventRepository::class);

        $event = $eventRepository->findBySlug(self::TEST_EVENT_SLUG);
        if ($event === null) {
            $event = $eventRepository->get(1);
        }

        return $userService->registerEmailUser($email, $event);
    }
}
