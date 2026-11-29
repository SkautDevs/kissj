<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Application\DateTimeUtils;
use kissj\Event\EventRepository;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRole;
use kissj\Programme\DTO\ProgrammePlaceCountsDTO;
use kissj\Programme\Place\ProgrammePlaceService;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeEnrolment;
use kissj\Programme\ProgrammeEnrolmentRepository;
use kissj\Programme\ProgrammeRepository;
use kissj\Programme\ProgrammeSection;
use kissj\User\User;
use kissj\User\UserService;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class ProgrammeRepositoryTest extends AppTestCase
{
    private const string TEST_EVENT_SLUG = 'test-event-slug';
    private const string DELETED_AT = '2020-01-02 03:04:05';

    public function testOccupancyAutoenrolledRoleFilterAndSoftDelete(): void
    {
        $app = $this->getTestApp();
        $eventRepository = $this->getService($app, EventRepository::class);
        $event = $eventRepository->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $programmeRepository = $this->getService($app, ProgrammeRepository::class);
        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);

        $istProgramme = $this->createProgramme($app, 'ist night game', null, [ParticipantRole::Ist], true);
        $tlProgramme = $this->createProgramme(
            $app,
            'tl workshop',
            null,
            [ParticipantRole::TroopLeader, ParticipantRole::TroopParticipant],
            true,
        );

        // functional tests share one persistent event; assert on the rows we created, not on event-global counts
        $istProgrammeIds = array_map(
            static fn (Programme $programme): int => $programme->id,
            $programmeRepository->findActiveAutoenrolledFor($event, ParticipantRole::Ist, null),
        );
        self::assertContains($istProgramme->id, $istProgrammeIds);
        self::assertNotContains($tlProgramme->id, $istProgrammeIds);

        $user = $this->registerUser($app, 'programme-repo-test@example.com');
        $userService = $this->getService($app, UserService::class);
        $participant = $userService->createParticipantSetRole($user, 'ist');

        $enrolment = new ProgrammeEnrolment();
        $enrolment->programme = $istProgramme;
        $enrolment->participant = $participant;
        $enrolmentRepository->persist($enrolment);

        self::assertSame(1, $enrolmentRepository->countActiveForProgramme($istProgramme));
        $occupancy = $enrolmentRepository->countActiveByProgramme($event);
        self::assertSame(1, $occupancy[$istProgramme->id] ?? 0);
        self::assertArrayNotHasKey($tlProgramme->id, $occupancy);

        $enrolmentRepository->softDelete($enrolment, DateTimeUtils::getDateTime());
        self::assertSame(0, $enrolmentRepository->countActiveForProgramme($istProgramme));
        self::assertNull($enrolmentRepository->findActive($istProgramme, $participant));

        $istProgramme->deletedAt = DateTimeUtils::getDateTime();
        $programmeRepository->persist($istProgramme);
        $activeIstIdsAfterDelete = array_map(
            static fn (Programme $programme): int => $programme->id,
            $programmeRepository->findActiveAutoenrolledFor($event, ParticipantRole::Ist, null),
        );
        self::assertNotContains($istProgramme->id, $activeIstIdsAfterDelete);
    }

    public function testCountProgrammesOfSectionIncludesSoftDeletedAndActiveCountSkipsThem(): void
    {
        $app = $this->getTestApp();
        $event = $this->getService($app, EventRepository::class)->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $programmeRepository = $this->getService($app, ProgrammeRepository::class);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'counted');
        $empty = $this->createProgrammeSection($app->getContainer(), $event, 'empty');
        $this->createProgramme($app, 'section active', $section, [ParticipantRole::Ist]);
        $deleted = $this->createProgramme($app, 'section deleted', $section, [ParticipantRole::Ist]);
        $deleted->deletedAt = DateTimeUtils::getDateTime();
        $programmeRepository->persist($deleted);

        self::assertSame(2, $programmeRepository->countIncludingDeletedForSection($section));
        self::assertSame(0, $programmeRepository->countIncludingDeletedForSection($empty));
        $counts = $programmeRepository->countBySection($event);
        self::assertSame(1, $counts[$section->id]->active);
        self::assertSame(1, $counts[$section->id]->deleted);
        self::assertArrayNotHasKey($empty->id, $counts);
    }

    public function testCountProgrammesOfPlaceIncludesSoftDeletedAndActiveCountSkipsThem(): void
    {
        $app = $this->getTestApp();
        $event = $this->getService($app, EventRepository::class)->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $programmeRepository = $this->getService($app, ProgrammeRepository::class);
        $placeService = $this->getService($app, ProgrammePlaceService::class);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'Program');
        $referenced = $placeService->findOrCreateByName($event, 'Referenced');
        $empty = $placeService->findOrCreateByName($event, 'Empty');
        $active = $this->createProgramme($app, 'place active', $section, [ParticipantRole::Ist]);
        $active->programmePlace = $referenced;
        $programmeRepository->persist($active);
        $deleted = $this->createProgramme($app, 'place deleted', $section, [ParticipantRole::Ist]);
        $deleted->programmePlace = $referenced;
        $deleted->deletedAt = DateTimeUtils::getDateTime();
        $programmeRepository->persist($deleted);

        self::assertSame(2, $programmeRepository->countIncludingDeletedForPlace($referenced));
        self::assertSame(0, $programmeRepository->countIncludingDeletedForPlace($empty));
        self::assertEquals(
            [$referenced->id => new ProgrammePlaceCountsDTO(1, 1)],
            $programmeRepository->countByPlace($event),
        );
    }

    public function testCreateEnrolmentIsActiveAndBelongsToProgrammeAndParticipant(): void
    {
        $app = $this->getTestApp();
        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);
        $programme = $this->createProgramme($app, 'create enrolment workshop', null, [ParticipantRole::Ist]);
        $participant = $this->getService($app, UserService::class)->createParticipantSetRole(
            $this->registerUser($app, 'create-enrolment@example.com'),
            'ist',
        );

        $enrolment = $enrolmentRepository->create($programme, $participant);

        self::assertSame($programme->id, $enrolment->programme->id);
        self::assertSame($participant->id, $enrolment->participant->id);
        self::assertSame($enrolment->id, $enrolmentRepository->findActive($programme, $participant)?->id);
    }

    public function testFindActiveTargetsOwnEnrolmentOnly(): void
    {
        $app = $this->getTestApp();
        $userService = $this->getService($app, UserService::class);
        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);

        $programme = $this->createProgramme($app, 'find active workshop', null, [ParticipantRole::Ist]);

        $ownParticipant = $userService->createParticipantSetRole(
            $this->registerUser($app, 'find-active-own@example.com'),
            'ist',
        );
        $otherParticipant = $userService->createParticipantSetRole(
            $this->registerUser($app, 'find-active-other@example.com'),
            'ist',
        );

        foreach ([$ownParticipant, $otherParticipant] as $participant) {
            $enrolment = new ProgrammeEnrolment();
            $enrolment->programme = $programme;
            $enrolment->participant = $participant;
            $enrolmentRepository->persist($enrolment);
        }

        $ownEnrolment = $enrolmentRepository->findActive($programme, $ownParticipant);
        self::assertNotNull($ownEnrolment);
        self::assertSame($ownParticipant->id, $ownEnrolment->participant->id);

        $enrolmentRepository->softDelete($ownEnrolment, DateTimeUtils::getDateTime());
        self::assertNull($enrolmentRepository->findActive($programme, $ownParticipant));
        // the other participant's active enrolment is untouched by the targeted lookup
        self::assertNotNull($enrolmentRepository->findActive($programme, $otherParticipant));
    }

    public function testActiveLookupsSkipSoftDeletedEnrolments(): void
    {
        $app = $this->getTestApp();
        $userService = $this->getService($app, UserService::class);
        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);

        $programme = $this->createProgramme($app, 'soft delete workshop', null, [ParticipantRole::Ist]);
        $participant = $userService->createParticipantSetRole(
            $this->registerUser($app, 'soft-delete-lookup@example.com'),
            'ist',
        );

        $first = new ProgrammeEnrolment();
        $first->programme = $programme;
        $first->participant = $participant;
        $enrolmentRepository->persist($first);
        $enrolmentRepository->softDelete($first, DateTimeUtils::getDateTime());

        $second = new ProgrammeEnrolment();
        $second->programme = $programme;
        $second->participant = $participant;
        $enrolmentRepository->persist($second);

        $forParticipant = $enrolmentRepository->findActiveForParticipant($participant);
        self::assertCount(1, $forParticipant);
        self::assertSame($second->id, $forParticipant[0]->id);

        $forProgramme = $enrolmentRepository->findActiveForProgramme($programme);
        self::assertCount(1, $forProgramme);
        self::assertSame($second->id, $forProgramme[0]->id);

        $active = $enrolmentRepository->findActive($programme, $participant);
        self::assertNotNull($active);
        self::assertSame($second->id, $active->id);
    }

    public function testFindActiveForParticipantListsOwnActiveProgrammesByStart(): void
    {
        $app = $this->getTestApp();
        $userService = $this->getService($app, UserService::class);
        $programmeRepository = $this->getService($app, ProgrammeRepository::class);
        $participant = $userService->createParticipantSetRole(
            $this->registerUser($app, 'find-for-participant-own@example.com'),
            'ist',
        );
        $otherParticipant = $userService->createParticipantSetRole(
            $this->registerUser($app, 'find-for-participant-other@example.com'),
            'ist',
        );

        $later = $this->createProgramme($app, 'participant later', null, [ParticipantRole::Ist]);
        $earlier = $this->createProgramme($app, 'participant earlier', null, [ParticipantRole::Ist]);
        $earlier->start = DateTimeUtils::getDateTime('2027-06-05 08:00');
        $programmeRepository->persist($earlier);
        $deleted = $this->createProgramme($app, 'participant deleted', null, [ParticipantRole::Ist]);
        $withdrawn = $this->createProgramme($app, 'participant withdrawn', null, [ParticipantRole::Ist]);
        $foreign = $this->createProgramme($app, 'participant foreign', null, [ParticipantRole::Ist]);

        $this->enrolParticipant($app, $later, $participant);
        $this->enrolParticipant($app, $earlier, $participant);
        $this->enrolParticipant($app, $deleted, $participant);
        $this->getService($app, ProgrammeEnrolmentRepository::class)
            ->softDelete($this->enrolParticipant($app, $withdrawn, $participant), DateTimeUtils::getDateTime());
        $this->enrolParticipant($app, $foreign, $otherParticipant);
        $deleted->deletedAt = DateTimeUtils::getDateTime();
        $programmeRepository->persist($deleted);

        self::assertSame(
            [$earlier->id, $later->id],
            array_map(
                static fn (Programme $programme): int => $programme->id,
                $programmeRepository->findActiveForParticipant($participant),
            ),
        );
    }

    public function testFindActiveAutoenrolledForRoleFiltersInRepository(): void
    {
        $app = $this->getTestApp();
        $eventRepository = $this->getService($app, EventRepository::class);
        $event = $eventRepository->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $programmeRepository = $this->getService($app, ProgrammeRepository::class);

        $istCeremony = $this->createProgramme($app, 'ist ceremony', null, [ParticipantRole::Ist], true);
        $istWorkshop = $this->createProgramme($app, 'ist workshop', null, [ParticipantRole::Ist]);
        $tlCeremony = $this->createProgramme($app, 'tl ceremony', null, [ParticipantRole::TroopLeader], true);

        $autoenrolledIstIds = array_map(
            static fn (Programme $programme): int => $programme->id,
            $programmeRepository->findActiveAutoenrolledFor($event, ParticipantRole::Ist, null),
        );
        self::assertContains($istCeremony->id, $autoenrolledIstIds);
        self::assertNotContains($istWorkshop->id, $autoenrolledIstIds);
        self::assertNotContains($tlCeremony->id, $autoenrolledIstIds);

        $istCeremony->deletedAt = DateTimeUtils::getDateTime();
        $programmeRepository->persist($istCeremony);
        $autoenrolledIstIdsAfterDelete = array_map(
            static fn (Programme $programme): int => $programme->id,
            $programmeRepository->findActiveAutoenrolledFor($event, ParticipantRole::Ist, null),
        );
        self::assertNotContains($istCeremony->id, $autoenrolledIstIdsAfterDelete);
    }

    public function testSoftDeleteStoresGivenTime(): void
    {
        $app = $this->getTestApp();
        $programme = $this->createProgramme($app, 'stored time workshop', null, [ParticipantRole::Ist]);
        $participant = $this->createIst($app, 'stored-time@example.com');
        $enrolment = $this->enrolParticipant($app, $programme, $participant);

        $this->getService($app, ProgrammeEnrolmentRepository::class)
            ->softDelete($enrolment, DateTimeUtils::getDateTime(self::DELETED_AT));

        $this->assertStoredDeletedAt($app, $enrolment);
    }

    public function testSoftDeleteAllActiveForProgrammeStoresGivenTimeAndCountsRows(): void
    {
        $app = $this->getTestApp();
        $programme = $this->createProgramme($app, 'bulk programme workshop', null, [ParticipantRole::Ist]);
        $first = $this->enrolParticipant($app, $programme, $this->createIst($app, 'bulk-programme-1@example.com'));
        $second = $this->enrolParticipant($app, $programme, $this->createIst($app, 'bulk-programme-2@example.com'));

        $removed = $this->getService($app, ProgrammeEnrolmentRepository::class)
            ->softDeleteAllActiveForProgramme($programme, DateTimeUtils::getDateTime(self::DELETED_AT));

        self::assertSame(2, $removed);
        $this->assertStoredDeletedAt($app, $first);
        $this->assertStoredDeletedAt($app, $second);
    }

    public function testSoftDeleteAllActiveForParticipantStoresGivenTimeAndCountsRows(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createIst($app, 'bulk-participant@example.com');
        $first = $this->enrolParticipant(
            $app,
            $this->createProgramme($app, 'bulk participant first', null, [ParticipantRole::Ist]),
            $participant,
        );
        $second = $this->enrolParticipant(
            $app,
            $this->createProgramme($app, 'bulk participant second', null, [ParticipantRole::Ist]),
            $participant,
        );

        $removed = $this->getService($app, ProgrammeEnrolmentRepository::class)
            ->softDeleteAllActiveForParticipant($participant, DateTimeUtils::getDateTime(self::DELETED_AT));

        self::assertSame(2, $removed);
        $this->assertStoredDeletedAt($app, $first);
        $this->assertStoredDeletedAt($app, $second);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createIst(App $app, string $email): Participant
    {
        return $this->getService($app, UserService::class)->createParticipantSetRole(
            $this->registerUser($app, $email),
            'ist',
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function assertStoredDeletedAt(App $app, ProgrammeEnrolment $enrolment): void
    {
        $stored = $this->fetchDeletedAt($app, 'programme_enrolment', $enrolment->id);

        self::assertIsString($stored);
        self::assertSame(
            DateTimeUtils::getDateTime(self::DELETED_AT)->getTimestamp(),
            DateTimeUtils::getDateTime($stored)->getTimestamp(),
        );
    }

    /**
     * @param App<ContainerInterface> $app
     * @param list<ParticipantRole> $roles
     */
    private function createProgramme(
        App $app,
        string $name,
        ?ProgrammeSection $section,
        array $roles,
        bool $isAutoenrolled = false,
    ): Programme {
        $programmeRepository = $this->getService($app, ProgrammeRepository::class);
        $eventRepository = $this->getService($app, EventRepository::class);

        $programme = new Programme();
        $programme->name = $name;
        $programme->description = 'description of ' . $name;
        $programme->start = DateTimeUtils::getDateTime('2027-06-05 10:00');
        $programme->end = DateTimeUtils::getDateTime('2027-06-05 12:00');
        $programme->capacity = 10;
        $programme->isAutoenrolled = $isAutoenrolled;
        $programme->event = $eventRepository->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $programme->section = $section
            ?? $this->createProgrammeSection($app->getContainer(), $programme->event, 'Program');
        $programme->roles = $roles;
        $programmeRepository->persist($programme);

        return $programme;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function enrolParticipant(
        App $app,
        Programme $programme,
        Participant $participant,
    ): ProgrammeEnrolment {
        $enrolment = new ProgrammeEnrolment();
        $enrolment->programme = $programme;
        $enrolment->participant = $participant;
        $this->getService($app, ProgrammeEnrolmentRepository::class)->persist($enrolment);

        return $enrolment;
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
