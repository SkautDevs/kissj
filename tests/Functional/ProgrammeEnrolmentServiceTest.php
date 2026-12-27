<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Application\DateTimeUtils;
use kissj\Event\EventRepository;
use kissj\Order\OrderService;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantRole;
use kissj\Participant\ParticipantService;
use kissj\Participant\Patrol\PatrolLeaderRepository;
use kissj\Participant\Patrol\PatrolParticipantRepository;
use kissj\Participant\Patrol\PatrolService;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeEnrolmentRepository;
use kissj\Programme\ProgrammeEnrolmentService;
use kissj\Programme\ProgrammePricing;
use kissj\Programme\ProgrammeRepository;
use kissj\Programme\ProgrammeSection;
use kissj\Programme\ProgrammeService;
use kissj\Telemetry\MetricName;
use kissj\Telemetry\Metrics;
use kissj\User\User;
use kissj\User\UserRepository;
use kissj\User\UserService;
use kissj\User\UserStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Slim\App;
use Tests\AppTestCase;

class ProgrammeEnrolmentServiceTest extends AppTestCase
{
    private const string TEST_EVENT_SLUG = 'test-event-slug';

    public function testCapacityIsEnforced(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $programme = $this->createProgramme($app, 'small workshop', null, 1);

        $first = $this->createPaidIstWithEmail($app, 'first-ist@example.com');
        $second = $this->createPaidIstWithEmail($app, 'second-ist@example.com');

        $service->enrol($first, $programme->id);

        $this->assertRefusedWith('full', fn () => $service->enrol($second, $programme->id));
    }

    public function testWithdrawFreesSpotAndReEnrolWorks(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $programme = $this->createProgramme($app, 'reusable workshop', null, 1);
        $ist = $this->createPaidIstWithEmail($app, 'reuse-ist@example.com');

        $service->enrol($ist, $programme->id);
        $service->withdraw($ist, $programme->id);
        $service->enrol($ist, $programme->id);
    }

    public function testEnrolLocksParticipantRow(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $programme = $this->createProgramme($app, 'locking workshop', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'locking-ist@example.com');
        $participantRepository = $this->createMock(ParticipantRepository::class);
        $participantRepository->expects(self::once())->method('lock')->with($ist);
        $service = new ProgrammeEnrolmentService(
            $this->getService($app, ProgrammeRepository::class),
            $this->getService($app, ProgrammeEnrolmentRepository::class),
            $participantRepository,
            $this->getService($app, UserRepository::class),
            $this->getService($app, OrderService::class),
            $this->getService($app, ProgrammePricing::class),
            $this->getService($app, Metrics::class),
            $this->getService($app, LoggerInterface::class),
        );

        $service->enrol($ist, $programme->id);
    }

    public function testEnrolRechecksPaidStatusFromDatabase(): void
    {
        $this->assertStaleStatusRefused(UserStatus::Open, 'stale-open-ist@example.com');
    }

    public function testEnrolOfCancelledParticipantRechecksStatusFromDatabase(): void
    {
        $this->assertStaleStatusRefused(UserStatus::Cancelled, 'stale-cancelled-ist@example.com');
    }

    public function testDuplicateEnrolmentRejected(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $programme = $this->createProgramme($app, 'once only', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'dup-ist@example.com');

        $service->enrol($ist, $programme->id);
        $this->assertRefusedWith('alreadyEnrolled', fn () => $service->enrol($ist, $programme->id));
    }

    public function testOverlapRejectedOthersAllowed(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $event = $this->getService($app, EventRepository::class)->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $workshops = $this->createProgrammeSection($app->getContainer(), $event, 'workshops', true);
        $games = $this->createProgrammeSection($app->getContainer(), $event, 'games', true);
        $morning = $this->createProgramme($app, 'morning', $workshops, 5, '2099-06-05 08:00', '2099-06-05 10:00');
        $overlapping = $this->createProgramme(
            $app,
            'overlapping',
            $workshops,
            5,
            '2099-06-05 09:00',
            '2099-06-05 11:00',
        );
        $touching = $this->createProgramme($app, 'touching', $workshops, 5, '2099-06-05 10:00', '2099-06-05 12:00');
        $otherGroup = $this->createProgramme($app, 'other group', $games, 5, '2099-06-05 09:00', '2099-06-05 11:00');

        $ist = $this->createPaidIstWithEmail($app, 'overlap-ist@example.com');

        $service->enrol($ist, $morning->id);

        $this->assertRefusedWith('conflict', fn () => $service->enrol($ist, $overlapping->id));

        $service->enrol($ist, $touching->id);
        $this->assertRefusedWith('conflict', fn () => $service->enrol($ist, $otherGroup->id));
    }

    public function testEnrolIsRefusedByAnOverlapInAnotherSection(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $event = $this->getService($app, EventRepository::class)->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $workshops = $this->createProgrammeSection($app->getContainer(), $event, 'workshops', true);
        $games = $this->createProgrammeSection($app->getContainer(), $event, 'games', true);
        $held = $this->createProgramme($app, 'held', $workshops, 5, '2099-06-05 08:00', '2099-06-05 10:00');
        $wanted = $this->createProgramme($app, 'wanted', $games, 5, '2099-06-05 09:00', '2099-06-05 11:00');
        $ist = $this->createPaidIstWithEmail($app, 'cross-section-ist@example.com');

        $service->enrol($ist, $held->id);

        $this->assertRefusedWith('conflict', fn () => $service->enrol($ist, $wanted->id));
        self::assertSame([$held->id], $this->getEnrolledProgrammeIds($app, $ist));
        self::assertSame(
            'Tento program se překrývá s jiným programem, na který už jsi přihlášený/á.',
            $this->translate($app, 'flash.warning.programmeConflict'),
        );
    }

    public function testOverlapOfTwoProgrammesWithCapacityIsRefusedWhateverTheirSections(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $event = $this->getService($app, EventRepository::class)->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $talks = $this->createProgrammeSection($app->getContainer(), $event, 'talks');
        $walks = $this->createProgrammeSection($app->getContainer(), $event, 'walks');
        $held = $this->createProgramme($app, 'held talk', $talks, 5, '2099-06-05 08:00', '2099-06-05 10:00');
        $wanted = $this->createProgramme($app, 'wanted walk', $walks, 5, '2099-06-05 09:00', '2099-06-05 11:00');
        $ist = $this->createPaidIstWithEmail($app, 'capacity-overlap-ist@example.com');

        $service->enrol($ist, $held->id);

        $this->assertRefusedWith('conflict', fn () => $service->enrol($ist, $wanted->id));
        self::assertSame([$held->id], $this->getEnrolledProgrammeIds($app, $ist));
    }

    public function testAnOpenProgrammeHeldDoesNotConflict(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $section = $this->createRequiredSection($app);
        $open = $this->createProgramme($app, 'open held', $section, null, '2099-06-05 08:00', '2099-06-05 10:00');
        $limited = $this->createProgramme($app, 'limited', $section, 5, '2099-06-05 09:00', '2099-06-05 11:00');
        $ist = $this->createPaidIstWithEmail($app, 'open-overlap-ist@example.com');
        $service->adminAssign($open, $ist);

        $service->enrol($ist, $limited->id);

        self::assertSame([$open->id, $limited->id], $this->getEnrolledProgrammeIds($app, $ist));
    }

    public function testEnrolIntoAnOpenProgrammeHasNoLimitAndNoConflict(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $section = $this->createRequiredSection($app);
        $limited = $this->createProgramme($app, 'held', $section, 5, '2099-06-05 08:00', '2099-06-05 10:00');
        $open = $this->createProgramme($app, 'open campfire', $section, null, '2099-06-05 09:00', '2099-06-05 11:00');
        $ist = $this->createPaidIstWithEmail($app, 'open-enrol-ist@example.com');
        $service->enrol($ist, $limited->id);

        $service->enrol($ist, $open->id);

        self::assertSame([$limited->id, $open->id], $this->getEnrolledProgrammeIds($app, $ist));
        $this->assertRefusedWith('alreadyEnrolled', fn () => $service->enrol($ist, $open->id));
    }

    public function testAnOpenProgrammeChangesOutsideTheEnrolmentWindow(): void
    {
        $app = $this->getTestApp();
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $open = $this->createProgramme($app, 'open without window', null, null);
        $limited = $this->createProgramme($app, 'limited without window', null, 5);
        $autoenrolled = $this->createProgramme($app, 'fixed without window', null, null, isAutoenrolled: true);
        $ist = $this->createPaidIstWithEmail($app, 'open-window-ist@example.com');

        $service->enrol($ist, $open->id);
        self::assertSame([$open->id], $this->getEnrolledProgrammeIds($app, $ist));
        $this->assertRefusedWith('closed', fn () => $service->enrol($ist, $limited->id));
        $this->assertRefusedWith('closed', fn () => $service->enrol($ist, $autoenrolled->id));
        $this->assertRefusedWith('closed', fn () => $service->enrol($ist, PHP_INT_MAX));
        $this->assertRefusedWith('closed', fn () => $service->withdraw($ist, $limited->id));
        $this->assertRefusedWith('closed', fn () => $service->swap($ist, $open->id, [$limited->id]));

        $service->withdraw($ist, $open->id);
        self::assertSame([], $this->getEnrolledProgrammeIds($app, $ist));
    }

    public function testAnOpenProgrammeKeepsTheOtherRefusals(): void
    {
        $app = $this->getTestApp();
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $started = $this->createProgramme($app, 'open started', null, null, '-1 hour', '+1 hour');
        $tlOnly = $this->createProgramme($app, 'open tl only', null, null, roles: [ParticipantRole::TroopLeader]);
        $open = $this->createProgramme($app, 'open not held', null, null);
        $ist = $this->createPaidIstWithEmail($app, 'open-refusals-ist@example.com');
        $service->adminAssign($started, $ist);

        $this->assertRefusedWith('started', fn () => $service->enrol($ist, $started->id));
        $this->assertRefusedWith('started', fn () => $service->withdraw($ist, $started->id));
        $this->assertRefusedWith('wrongRole', fn () => $service->enrol($ist, $tlOnly->id));
        $this->assertRefusedWith('notEnrolled', fn () => $service->withdraw($ist, $open->id));

        $user = $ist->getUserButNotNull();
        $user->status = UserStatus::Approved;
        $this->getService($app, UserRepository::class)->persist($user);
        $this->assertRefusedWith('notPaid', fn () => $service->enrol($ist, $open->id));
        $this->assertRefusedWith('notPaid', fn () => $service->withdraw($ist, $open->id));
    }

    public function testAdminAssignsToAnOpenProgrammeWithoutLimit(): void
    {
        $app = $this->getTestApp();
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $open = $this->createProgramme($app, 'open assigned', null, null);

        $service->adminAssign($open, $this->createPaidIstWithEmail($app, 'open-first-ist@example.com'));
        $service->adminAssign($open, $this->createPaidIstWithEmail($app, 'open-second-ist@example.com'));
        $service->adminAssign($open, $this->createPaidIstWithEmail($app, 'open-third-ist@example.com'));

        self::assertSame(
            3,
            $this->getService($app, ProgrammeEnrolmentRepository::class)->countActiveForProgramme($open),
        );
    }

    public function testWrongRoleRejected(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $tlOnly = $this->createProgramme(
            $app,
            'tl only',
            null,
            5,
            '2099-06-05 08:00',
            '2099-06-05 10:00',
            [ParticipantRole::TroopLeader],
        );
        $ist = $this->createPaidIstWithEmail($app, 'wrong-role-ist@example.com');

        $this->assertRefusedWith('wrongRole', fn () => $service->enrol($ist, $tlOnly->id));
    }

    public function testAutoenrolledCannotBeEnrolled(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $ceremony = $this->createProgramme(
            $app,
            'opening ceremony',
            null,
            1,
            '2099-06-05 08:00',
            '2099-06-05 10:00',
            null,
            true,
        );
        $ist = $this->createPaidIstWithEmail($app, 'ceremony-ist@example.com');

        $this->assertRefusedWith('notPossible', fn () => $service->enrol($ist, $ceremony->id));
    }

    public function testAutoenrolledCannotBeWithdrawn(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $ceremony = $this->createProgramme($app, 'closing ceremony', null, 1, isAutoenrolled: true);
        $ist = $this->createPaidIstWithEmail($app, 'ceremony-withdraw-ist@example.com');

        $this->assertRefusedWith('notPossible', fn () => $service->withdraw($ist, $ceremony->id));
    }

    public function testEnrolInAStartedProgrammeIsRefused(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $started = $this->createStartedProgramme($app, 'started workshop');
        $ist = $this->createPaidIstWithEmail($app, 'late-enrol-ist@example.com');

        $this->assertRefusedWith('started', fn () => $service->enrol($ist, $started->id));
        self::assertSame([], $this->getEnrolledProgrammeIds($app, $ist));
        self::assertSame(
            'Tento program už začal, přihlášení na něj už nejde změnit.',
            $this->translate($app, 'flash.warning.programmeStarted'),
        );
    }

    public function testWithdrawFromAStartedProgrammeIsRefused(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $started = $this->createStartedProgramme($app, 'started held workshop');
        $ist = $this->createPaidIstWithEmail($app, 'late-withdraw-ist@example.com');
        $service->adminAssign($started, $ist);
        $enrolment = $this->getService($app, ProgrammeEnrolmentRepository::class)->findActive($started, $ist);
        self::assertNotNull($enrolment);

        $this->assertRefusedWith('started', fn () => $service->withdraw($ist, $started->id));
        self::assertNull($this->fetchDeletedAt($app, 'programme_enrolment', $enrolment->id));
    }

    public function testStartedComesAfterNotPossibleAndBeforeTheRole(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $ceremony = $this->createStartedProgramme($app, 'started ceremony', isAutoenrolled: true);
        $tlOnly = $this->createStartedProgramme($app, 'started tl only', [ParticipantRole::TroopLeader]);
        $ist = $this->createPaidIstWithEmail($app, 'started-order-ist@example.com');

        $this->assertRefusedWith('notPossible', fn () => $service->enrol($ist, $ceremony->id));
        $this->assertRefusedWith('notPossible', fn () => $service->withdraw($ist, $ceremony->id));
        $this->assertRefusedWith('started', fn () => $service->enrol($ist, $tlOnly->id));
        $this->assertRefusedWith('started', fn () => $service->withdraw($ist, $tlOnly->id));
    }

    public function testAnAdminStillAssignsAndRemovesAfterTheStart(): void
    {
        $app = $this->getTestApp();
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $started = $this->createStartedProgramme($app, 'started admin workshop');
        $ist = $this->createPaidIstWithEmail($app, 'started-admin-ist@example.com');

        $service->adminAssign($started, $ist);
        self::assertSame([$started->id], $this->getEnrolledProgrammeIds($app, $ist));

        $service->adminRemove($started, $ist);
        self::assertSame([], $this->getEnrolledProgrammeIds($app, $ist));
    }

    public function testAutoenrolledDoesNotConflict(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $event = $this->getService($app, EventRepository::class)->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $main = $this->createProgrammeSection($app->getContainer(), $event, 'main', true);
        // same section + same time as ceremony - still open for enrolment
        $this->createProgramme($app, 'ceremony', $main, 1, '2099-06-05 08:00', '2099-06-05 12:00', null, true);
        $workshop = $this->createProgramme(
            $app,
            'workshop during ceremony',
            $main,
            5,
            '2099-06-05 09:00',
            '2099-06-05 10:00',
        );
        $ist = $this->createPaidIstWithEmail($app, 'during-ceremony-ist@example.com');

        $service->enrol($ist, $workshop->id);
    }

    public function testAdminAssignBypassesEverythingAndRemoveWorks(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);
        $full = $this->createProgramme($app, 'full one', null, 1);
        $blocker = $this->createPaidIstWithEmail($app, 'blocker-ist@example.com');
        $service->enrol($blocker, $full->id);

        $overridden = $this->createPaidIstWithEmail($app, 'override-ist@example.com');
        $service->adminAssign($full, $overridden);
        self::assertSame(2, $enrolmentRepository->countActiveForProgramme($full));

        $service->adminRemove($full, $overridden);
        self::assertSame(1, $enrolmentRepository->countActiveForProgramme($full));
    }

    public function testAdminAssignCalledTwiceIsIdempotent(): void
    {
        $app = $this->getTestApp();
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);
        $programme = $this->createProgramme($app, 'double assign', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'double-assign-ist@example.com');

        $service->adminAssign($programme, $ist);

        $this->assertRefusedWith('alreadyAssigned', fn () => $service->adminAssign($programme, $ist));
        self::assertSame(1, $enrolmentRepository->countActiveForProgramme($programme));
    }

    public function testAdminRemoveOfNotAssignedParticipantIsRefused(): void
    {
        $app = $this->getTestApp();
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $programme = $this->createProgramme($app, 'remove unassigned', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'remove-unassigned-ist@example.com');

        $this->assertRefusedWith('notAssigned', fn () => $service->adminRemove($programme, $ist));
    }

    public function testAdminAssignOnAutoenrolledProgrammeIsRefused(): void
    {
        $app = $this->getTestApp();
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $ceremony = $this->createProgramme(
            $app,
            'admin-assign ceremony',
            null,
            999,
            '2099-06-05 08:00',
            '2099-06-05 10:00',
            null,
            true,
        );
        $ist = $this->createPaidIstWithEmail($app, 'admin-assign-ceremony-ist@example.com');

        $this->assertRefusedWith('autoenrolledNoAssign', fn () => $service->adminAssign($ceremony, $ist));
    }

    public function testAdminAssignRefusesAProgrammeSwitchedToAutoenrolledMeanwhile(): void
    {
        $app = $this->getTestApp();
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $programme = $this->createProgramme($app, 'became a ceremony', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'became-ceremony-ist@example.com');
        $this->switchAutoenrolledInDatabase($app, $programme, true);

        $this->assertRefusedWith('autoenrolledNoAssign', fn () => $service->adminAssign($programme, $ist));

        self::assertSame([], $this->getEnrolledProgrammeIds($app, $ist));
    }

    public function testAdminAssignAcceptsAProgrammeNoLongerAutoenrolled(): void
    {
        $app = $this->getTestApp();
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $programme = $this->createProgramme($app, 'was a ceremony', null, 5, isAutoenrolled: true);
        $ist = $this->createPaidIstWithEmail($app, 'was-ceremony-ist@example.com');
        $this->switchAutoenrolledInDatabase($app, $programme, false);

        $service->adminAssign($programme, $ist);

        self::assertSame([$programme->id], $this->getEnrolledProgrammeIds($app, $ist));
    }

    public function testAdminAssignOnCancelledParticipantIsRefused(): void
    {
        $app = $this->getTestApp();
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $userRepository = $this->getService($app, UserRepository::class);
        $programme = $this->createProgramme($app, 'cancelled-assign workshop', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'cancelled-assign-ist@example.com');

        $user = $ist->getUserButNotNull();
        $user->status = UserStatus::Cancelled;
        $userRepository->persist($user);

        $this->assertRefusedWith('cancelledNoAssign', fn () => $service->adminAssign($programme, $ist));
    }

    public function testAdminAssignRechecksCancelledStatusFromDatabase(): void
    {
        $app = $this->getTestApp();
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $userRepository = $this->getService($app, UserRepository::class);
        $programme = $this->createProgramme($app, 'stale assign workshop', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'stale-assign-ist@example.com');
        $freshUser = $userRepository->get($ist->getUserButNotNull()->id);
        self::assertTrue($userRepository->claimStatusChange($freshUser, UserStatus::Paid, UserStatus::Cancelled));
        self::assertSame(UserStatus::Paid, $ist->getUserButNotNull()->status);

        $this->assertRefusedWith('cancelledNoAssign', fn () => $service->adminAssign($programme, $ist));

        self::assertSame(0, $this->getService($app, ProgrammeEnrolmentRepository::class)
            ->countActiveForProgramme($programme));
    }

    public function testAdminAssignOnProgrammeDeletedMeanwhileIsRefusedAsNotFound(): void
    {
        $app = $this->getTestApp();
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $programmeRepository = $this->getService($app, ProgrammeRepository::class);
        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);
        $programme = $this->createProgramme($app, 'deleted before assign', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'deleted-assign-ist@example.com');
        $staleProgramme = $programmeRepository->get($programme->id);

        $this->getService($app, ProgrammeService::class)->deleteProgramme($programme);
        $this->assertRefusedWith('notFound', fn () => $service->adminAssign($staleProgramme, $ist));

        self::assertSame(0, $enrolmentRepository->countActiveForProgramme($programme));
    }

    public function testEnrolOnNonexistentProgrammeIsRefusedAsNotFound(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $ist = $this->createPaidIstWithEmail($app, 'nonexistent-enrol-ist@example.com');

        $this->assertRefusedWith('notFound', fn () => $service->enrol($ist, PHP_INT_MAX));
    }

    public function testEnrolOnSoftDeletedProgrammeIsRefusedAsNotFound(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $programme = $this->createProgramme($app, 'deleted before enrol', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'deleted-enrol-ist@example.com');

        $this->getService($app, ProgrammeService::class)->deleteProgramme($programme);
        $this->assertRefusedWith('notFound', fn () => $service->enrol($ist, $programme->id));
    }

    public function testWithdrawOnNonexistentProgrammeIsRefusedAsNotFound(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $ist = $this->createPaidIstWithEmail($app, 'nonexistent-withdraw-ist@example.com');

        $this->assertRefusedWith('notFound', fn () => $service->withdraw($ist, PHP_INT_MAX));
    }

    public function testWithdrawOnSoftDeletedProgrammeIsRefusedAsNotFound(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $programme = $this->createProgramme($app, 'deleted before withdraw', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'deleted-withdraw-ist@example.com');
        $service->enrol($ist, $programme->id);

        $this->getService($app, ProgrammeService::class)->deleteProgramme($programme);
        $this->assertRefusedWith('notFound', fn () => $service->withdraw($ist, $programme->id));
    }

    public function testUnpaidParticipantIsRefusedFirst(): void
    {
        $app = $this->getTestApp();
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $user = $this->registerUser($app, 'not-paid-ist@example.com');
        $ist = $this->getService($app, UserService::class)->createParticipantSetRole($user, 'ist');

        $this->assertRefusedWith('notPaid', fn () => $service->enrol($ist, PHP_INT_MAX));
        $this->assertRefusedWith('notPaid', fn () => $service->withdraw($ist, PHP_INT_MAX));
    }

    public function testRefusedWritesAreCountedAsRefusals(): void
    {
        $app = $this->getTestApp();
        $user = $this->registerUser($app, 'counted-refusal-ist@example.com');
        $ist = $this->getService($app, UserService::class)->createParticipantSetRole($user, 'ist');
        $metrics = $this->createMock(Metrics::class);
        $expectedActions = ['programmes.enrolled', 'programmes.withdrawn'];
        $metrics->expects(self::exactly(2))
            ->method('count')
            ->willReturnCallback(
                static function (MetricName $name, int $value, array $attributes) use (&$expectedActions): void {
                    self::assertSame('programmes.enrolment_refused', $name->value);
                    self::assertSame(1, $value);
                    self::assertSame(
                        [
                            'event' => self::TEST_EVENT_SLUG,
                            'error' => 'notPaid',
                            'action' => array_shift($expectedActions),
                        ],
                        $attributes,
                    );
                },
            );
        $service = new ProgrammeEnrolmentService(
            $this->getService($app, ProgrammeRepository::class),
            $this->getService($app, ProgrammeEnrolmentRepository::class),
            $this->getService($app, ParticipantRepository::class),
            $this->getService($app, UserRepository::class),
            $this->getService($app, OrderService::class),
            $this->getService($app, ProgrammePricing::class),
            $metrics,
            $this->getService($app, LoggerInterface::class),
        );

        $this->assertRefusedWith('notPaid', fn () => $service->enrol($ist, PHP_INT_MAX));
        $this->assertRefusedWith('notPaid', fn () => $service->withdraw($ist, PHP_INT_MAX));
    }

    public function testRefusalFromInsideTheWithdrawTransactionIsCountedOnce(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $programme = $this->createProgramme($app, 'counted withdraw workshop', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'counted-withdraw-ist@example.com');
        $metrics = $this->createMock(Metrics::class);
        $metrics->expects(self::once())
            ->method('count')
            ->willReturnCallback(
                static function (MetricName $name, int $value, array $attributes): void {
                    self::assertSame('programmes.enrolment_refused', $name->value);
                    self::assertSame(1, $value);
                    self::assertSame(
                        [
                            'event' => self::TEST_EVENT_SLUG,
                            'error' => 'notEnrolled',
                            'action' => 'programmes.withdrawn',
                        ],
                        $attributes,
                    );
                },
            );
        $service = new ProgrammeEnrolmentService(
            $this->getService($app, ProgrammeRepository::class),
            $this->getService($app, ProgrammeEnrolmentRepository::class),
            $this->getService($app, ParticipantRepository::class),
            $this->getService($app, UserRepository::class),
            $this->getService($app, OrderService::class),
            $this->getService($app, ProgrammePricing::class),
            $metrics,
            $this->getService($app, LoggerInterface::class),
        );

        $this->assertRefusedWith('notEnrolled', fn () => $service->withdraw($ist, $programme->id));
    }

    public function testClosedWindowIsRefusedBeforeProgrammeLookup(): void
    {
        $app = $this->getTestApp();
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $event = $this->getService($app, EventRepository::class)->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $this->mutateEventForTest($app->getContainer(), $event, [
            'programmeEnrolmentStart' => DateTimeUtils::getDateTime('-2 hours'),
            'programmeEnrolmentEnd' => DateTimeUtils::getDateTime('-1 hour'),
        ]);
        $ist = $this->createPaidIstWithEmail($app, 'closed-window-ist@example.com');

        $this->assertRefusedWith('closed', fn () => $service->enrol($ist, PHP_INT_MAX));
        $this->assertRefusedWith('closed', fn () => $service->withdraw($ist, PHP_INT_MAX));
    }

    public function testSwapWithdrawsTheListedAndEnrolsInTheTarget(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $section = $this->createRequiredSection($app);
        $held = $this->createProgramme($app, 'swapped out', $section, 5);
        $target = $this->createProgramme($app, 'swapped in', $section, 5);
        $ist = $this->createPaidIstWithEmail($app, 'swap-ist@example.com');
        $service->enrol($ist, $held->id);
        $heldEnrolment = $this->getService($app, ProgrammeEnrolmentRepository::class)->findActive($held, $ist);
        self::assertNotNull($heldEnrolment);

        $service->swap($ist, $target->id, [$held->id]);

        self::assertSame([$target->id], $this->getEnrolledProgrammeIds($app, $ist));
        self::assertNotNull($this->fetchDeletedAt($app, 'programme_enrolment', $heldEnrolment->id));
        self::assertSame(
            [['programmeId' => $target->id, 'withdrawFromIds' => [$held->id], 'participantId' => $ist->id]],
            $this->getLoggedContexts('Swapped programmes of participant'),
        );
    }

    public function testSwapIntoAFullProgrammeChangesNothing(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $section = $this->createRequiredSection($app);
        $held = $this->createProgramme($app, 'kept for full', $section, 5);
        $full = $this->createProgramme($app, 'full target', $section, 1);
        $service->enrol($this->createPaidIstWithEmail($app, 'swap-blocker-ist@example.com'), $full->id);
        $ist = $this->createPaidIstWithEmail($app, 'swap-full-ist@example.com');
        $service->enrol($ist, $held->id);

        $this->assertRefusedWith('full', fn () => $service->swap($ist, $full->id, [$held->id]));

        self::assertSame([$held->id], $this->getEnrolledProgrammeIds($app, $ist));
        self::assertSame([], $this->getLoggedContexts('Swapped programmes of participant'));
    }

    public function testSwapIntoAnOpenProgrammeWorks(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $held = $this->createProgramme($app, 'left for open', null, 5);
        $open = $this->createProgramme($app, 'open target', null, null);
        $ist = $this->createPaidIstWithEmail($app, 'swap-open-ist@example.com');
        $service->enrol($ist, $held->id);

        $service->swap($ist, $open->id, [$held->id]);

        self::assertSame([$open->id], $this->getEnrolledProgrammeIds($app, $ist));
    }

    public function testSwapThatFailsAfterItsFirstWriteChangesNothing(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);
        $first = $this->createProgramme($app, 'first rolled back', null, 5);
        $second = $this->createProgramme($app, 'second rolled back', null, 5, '2099-06-05 12:00', '2099-06-05 14:00');
        $target = $this->createProgramme($app, 'never reached', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'swap-rollback-ist@example.com');
        $service->enrol($ist, $first->id);
        $service->enrol($ist, $second->id);

        $idsBeforeTheFailure = null;
        $enrolmentRepository->onBeforeCreate[] = function () use ($app, $ist, &$idsBeforeTheFailure): void {
            $idsBeforeTheFailure = $this->getEnrolledProgrammeIds($app, $ist);

            throw new RuntimeException('the write failed');
        };

        $thrown = null;
        try {
            $service->swap($ist, $target->id, [$first->id, $second->id]);
        } catch (RuntimeException $exception) {
            $thrown = $exception;
        }

        self::assertSame('the write failed', $thrown?->getMessage());
        self::assertSame([], $idsBeforeTheFailure, 'the withdrawals were not written before the failure');
        self::assertSame([$first->id, $second->id], $this->getEnrolledProgrammeIds($app, $ist));
        self::assertSame([], $this->getLoggedContexts('Swapped programmes of participant'));
    }

    public function testSwapIsRefusedByAConflictThatIsNotListed(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $section = $this->createRequiredSection($app);
        $listed = $this->createProgramme($app, 'listed', $section, 5, '2099-06-05 08:00', '2099-06-05 10:00');
        $unlisted = $this->createProgramme($app, 'unlisted', $section, 5, '2099-06-05 10:00', '2099-06-05 12:00');
        $target = $this->createProgramme($app, 'spanning', $section, 5, '2099-06-05 09:00', '2099-06-05 11:00');
        $ist = $this->createPaidIstWithEmail($app, 'swap-conflict-ist@example.com');
        $service->enrol($ist, $listed->id);
        $service->enrol($ist, $unlisted->id);

        $this->assertRefusedWith('conflict', fn () => $service->swap($ist, $target->id, [$listed->id]));

        self::assertSame([$listed->id, $unlisted->id], $this->getEnrolledProgrammeIds($app, $ist));
    }

    public function testSwapOutOfTwoConflictingAssignments(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $section = $this->createRequiredSection($app);
        $first = $this->createProgramme($app, 'first assigned', $section, 5);
        $second = $this->createProgramme($app, 'second assigned', $section, 5);
        $target = $this->createProgramme($app, 'instead of both', $section, 5);
        $ist = $this->createPaidIstWithEmail($app, 'swap-two-ist@example.com');
        $service->adminAssign($first, $ist);
        $service->adminAssign($second, $ist);

        $service->swap($ist, $target->id, [$first->id, $second->id]);

        self::assertSame([$target->id], $this->getEnrolledProgrammeIds($app, $ist));
    }

    public function testSwapWithdrawsAListedProgrammeThatDoesNotOverlap(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $section = $this->createRequiredSection($app);
        $elsewhen = $this->createProgramme($app, 'next day', $section, 5, '2099-06-06 10:00', '2099-06-06 12:00');
        $target = $this->createProgramme($app, 'this day', $section, 5);
        $ist = $this->createPaidIstWithEmail($app, 'swap-apart-ist@example.com');
        $service->enrol($ist, $elsewhen->id);

        $service->swap($ist, $target->id, [$elsewhen->id]);

        self::assertSame([$target->id], $this->getEnrolledProgrammeIds($app, $ist));
    }

    public function testSwapListingAProgrammeNotHeldIsRefused(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $held = $this->createProgramme($app, 'held', null, 5);
        $notHeld = $this->createProgramme($app, 'not held', null, 5);
        $target = $this->createProgramme($app, 'target', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'swap-not-held-ist@example.com');
        $service->enrol($ist, $held->id);

        $this->assertRefusedWith(
            'notEnrolled',
            fn () => $service->swap($ist, $target->id, [$held->id, $notHeld->id]),
        );

        self::assertSame([$held->id], $this->getEnrolledProgrammeIds($app, $ist));
    }

    public function testSwapOutOfAStartedProgrammeIsRefused(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $started = $this->createStartedProgramme($app, 'started swapped out');
        $target = $this->createProgramme($app, 'later target', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'swap-started-ist@example.com');
        $service->adminAssign($started, $ist);

        $this->assertRefusedWith('started', fn () => $service->swap($ist, $target->id, [$started->id]));

        self::assertSame([$started->id], $this->getEnrolledProgrammeIds($app, $ist));
    }

    public function testSwapOutOfAnAutoenrolledProgrammeIsNotPossible(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $ceremony = $this->createProgramme($app, 'fixed ceremony', null, 5, isAutoenrolled: true);
        $target = $this->createProgramme($app, 'instead of ceremony', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'swap-ceremony-ist@example.com');

        $this->assertRefusedWith('notPossible', fn () => $service->swap($ist, $target->id, [$ceremony->id]));

        self::assertSame([], $this->getEnrolledProgrammeIds($app, $ist));
    }

    public function testSwapIntoAHeldProgrammeIsAlreadyEnrolled(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $first = $this->createProgramme($app, 'first held', null, 5);
        $second = $this->createProgramme($app, 'second held', null, 5, '2099-06-05 12:00', '2099-06-05 14:00');
        $ist = $this->createPaidIstWithEmail($app, 'swap-held-ist@example.com');
        $service->enrol($ist, $first->id);
        $service->enrol($ist, $second->id);

        $this->assertRefusedWith('alreadyEnrolled', fn () => $service->swap($ist, $second->id, [$first->id]));
        $this->assertRefusedWith('alreadyEnrolled', fn () => $service->swap($ist, $second->id, [$second->id]));

        self::assertSame([$first->id, $second->id], $this->getEnrolledProgrammeIds($app, $ist));
    }

    public function testSwapChecksTheTargetBeforeTheListed(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $tlOnly = $this->createProgramme($app, 'tl only target', null, 5, roles: [ParticipantRole::TroopLeader]);
        $notHeld = $this->createProgramme($app, 'not held either', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'swap-target-first-ist@example.com');

        $this->assertRefusedWith('wrongRole', fn () => $service->swap($ist, $tlOnly->id, [$notHeld->id]));
    }

    public function testSwapChecksTheListedInTheOrderSent(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $target = $this->createProgramme($app, 'ordered target', null, 5);
        $notHeld = $this->createProgramme($app, 'ordered not held', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'swap-order-ist@example.com');

        $this->assertRefusedWith(
            'notEnrolled',
            fn () => $service->swap($ist, $target->id, [$notHeld->id, PHP_INT_MAX]),
        );
        $this->assertRefusedWith(
            'notFound',
            fn () => $service->swap($ist, $target->id, [PHP_INT_MAX, $notHeld->id]),
        );
    }

    public function testSwapIsRefusedForAnUnpaidParticipantAndOutsideTheWindow(): void
    {
        $app = $this->getTestApp();
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $user = $this->registerUser($app, 'swap-not-paid-ist@example.com');
        $unpaid = $this->getService($app, UserService::class)->createParticipantSetRole($user, 'ist');
        $paid = $this->createPaidIstWithEmail($app, 'swap-closed-ist@example.com');

        $this->assertRefusedWith('notPaid', fn () => $service->swap($unpaid, PHP_INT_MAX, [PHP_INT_MAX]));
        $this->assertRefusedWith('closed', fn () => $service->swap($paid, PHP_INT_MAX, [PHP_INT_MAX]));
    }

    #[DataProvider('swapTargetPositions')]
    public function testSwapLocksTheProgrammesInAscendingIdOrder(int $targetPosition): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $ids = [
            $this->createProgramme($app, 'lowest id', null, 5, '2099-06-05 08:00', '2099-06-05 10:00')->id,
            $this->createProgramme($app, 'middle id', null, 5)->id,
            $this->createProgramme($app, 'highest id', null, 5, '2099-06-05 12:00', '2099-06-05 14:00')->id,
        ];
        $targetId = $ids[$targetPosition];
        $listedIds = array_values(array_diff($ids, [$targetId]));
        $ist = $this->createPaidIstWithEmail($app, 'swap-locks-ist@example.com');
        foreach ($listedIds as $listedId) {
            $service->enrol($ist, $listedId);
        }
        $queries = $this->attachQueryCounter($app);

        $service->swap($ist, $targetId, array_reverse($listedIds));

        // the two shapes only Repository::lockRow() and Repository::findWithLock() write
        $lockPattern = '/^SELECT (?:id|\*) FROM \W?(participant|programme)\W? WHERE id = (\d+)/';
        $locks = [];
        foreach ($queries as $query) {
            if (preg_match($lockPattern, $query, $lock) === 1) {
                $locks[] = $lock[1] . ' ' . $lock[2];
            }
        }
        self::assertSame(
            [
                'participant ' . $ist->id,
                ...array_map(static fn (int $id): string => 'programme ' . $id, $ids),
            ],
            $locks,
        );
    }

    /**
     * @return array<string, array{int}>
     */
    public static function swapTargetPositions(): array
    {
        return [
            'the target has the lowest id' => [0],
            'the target is in the middle' => [1],
            'the target has the highest id' => [2],
        ];
    }

    public function testSwapCountsItsOutcome(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $held = $this->createProgramme($app, 'counted swapped out', null, 5);
        $target = $this->createProgramme($app, 'counted swapped in', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'swap-counted-ist@example.com');
        $this->getService($app, ProgrammeEnrolmentService::class)->enrol($ist, $held->id);

        $this->createServiceWithMetrics(
            $app,
            $this->expectOneCount('programmes.swapped', ['event' => self::TEST_EVENT_SLUG]),
        )->swap($ist, $target->id, [$held->id]);

        $refusing = $this->createServiceWithMetrics(
            $app,
            $this->expectOneCount('programmes.enrolment_refused', [
                'event' => self::TEST_EVENT_SLUG,
                'error' => 'alreadyEnrolled',
                'action' => 'programmes.swapped',
            ]),
        );
        $this->assertRefusedWith('alreadyEnrolled', fn () => $refusing->swap($ist, $target->id, [$held->id]));
    }

    public function testDeletingPatrolParticipantRemovesTheirEnrolments(): void
    {
        $app = $this->getTestApp();
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $patrolService = $this->getService($app, PatrolService::class);
        $patrolParticipantRepository = $this->getService($app, PatrolParticipantRepository::class);
        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);
        $programme = $this->createProgramme(
            $app,
            'patrol member programme',
            null,
            5,
            roles: [ParticipantRole::PatrolParticipant],
        );
        $leaderParticipant = $this->createParticipantWithRole($app->getContainer(), 'pl');
        $patrolLeader = $this->getService($app, PatrolLeaderRepository::class)->get($leaderParticipant->id);
        $patrolParticipant = $patrolService->createPatrolParticipant($patrolLeader);
        $patrolParticipantRepository->persist($patrolParticipant);
        $service->adminAssign($programme, $patrolParticipant);
        self::assertSame(1, $enrolmentRepository->countActiveForProgramme($programme));

        $patrolService->deletePatrolParticipant($patrolParticipant);

        self::assertSame(0, $enrolmentRepository->countActiveForProgramme($programme));
    }

    public function testCancelParticipantFreesProgrammes(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $participantService = $this->getService($app, ParticipantService::class);
        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);
        $programme = $this->createProgramme($app, 'freed on cancel', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'cancelled-ist@example.com');
        $service->enrol($ist, $programme->id);

        $participantService->cancelParticipant($ist);

        self::assertCount(0, $enrolmentRepository->findActiveForParticipant($ist));
    }

    public function testEnrolAndWithdrawAreLogged(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $programme = $this->createProgramme($app, 'logged workshop', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'logged-ist@example.com');
        $expectedContext = ['programmeId' => $programme->id, 'participantId' => $ist->id];

        $service->enrol($ist, $programme->id);
        self::assertSame([$expectedContext], $this->getLoggedContexts('Enrolled participant in programme'));

        $service->withdraw($ist, $programme->id);
        self::assertSame([$expectedContext], $this->getLoggedContexts('Withdrew participant from programme'));
    }

    public function testAdminAssignAndRemoveAreLogged(): void
    {
        $app = $this->getTestApp();
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $programme = $this->createProgramme($app, 'admin logged workshop', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'admin-logged-ist@example.com');
        $expectedContext = ['programmeId' => $programme->id, 'participantId' => $ist->id];

        $service->adminAssign($programme, $ist);
        self::assertSame([$expectedContext], $this->getLoggedContexts('Assigned participant to programme'));

        $service->adminRemove($programme, $ist);
        self::assertSame([$expectedContext], $this->getLoggedContexts('Removed participant from programme'));
    }

    public function testRefusedEnrolmentChangesAreNotLogged(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $programme = $this->createProgramme($app, 'refused logged workshop', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'refused-logged-ist@example.com');
        $fullProgramme = $this->createProgramme($app, 'full logged workshop', null, 1);
        $service->enrol($this->createPaidIstWithEmail($app, 'full-logged-ist@example.com'), $fullProgramme->id);
        $loggedEnrolments = count($this->getLoggedContexts('Enrolled participant in programme'));

        $this->assertRefusedWith('full', fn () => $service->enrol($ist, $fullProgramme->id));
        self::assertCount($loggedEnrolments, $this->getLoggedContexts('Enrolled participant in programme'));

        $this->assertRefusedWith('notEnrolled', fn () => $service->withdraw($ist, $programme->id));
        $this->assertRefusedWith('notAssigned', fn () => $service->adminRemove($programme, $ist));
        $service->adminAssign($programme, $ist);
        $this->assertRefusedWith('alreadyAssigned', fn () => $service->adminAssign($programme, $ist));

        self::assertSame(
            [['programmeId' => $programme->id, 'participantId' => $ist->id]],
            $this->getLoggedContexts('Assigned participant to programme'),
        );
        self::assertSame([], $this->getLoggedContexts('Withdrew participant from programme'));
        self::assertSame([], $this->getLoggedContexts('Removed participant from programme'));
    }

    public function testFreeAllProgrammesLogsOnlyWhenSomethingWasFreed(): void
    {
        $app = $this->getTestApp();
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $first = $this->createProgramme($app, 'freed logged first', null, 5);
        $second = $this->createProgramme($app, 'freed logged second', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'freed-logged-ist@example.com');
        $service->adminAssign($first, $ist);
        $service->adminAssign($second, $ist);

        $service->freeAllProgrammes($ist);
        $service->freeAllProgrammes($ist);

        self::assertSame(
            [['participantId' => $ist->id, 'enrolmentCount' => 2]],
            $this->getLoggedContexts('Freed programme enrolments of participant'),
        );
    }

    public function testWrongSubcampRejected(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $programme = $this->createProgramme($app, 'green only', null, 5, subcamps: ['green']);
        $leader = $this->createPaidGroupMember($app, 'tl', 'orange');

        $this->assertRefusedWith('wrongSubcamp', fn () => $service->enrol($leader, $programme->id));

        self::assertSame(0, $this->getService($app, ProgrammeEnrolmentRepository::class)
            ->countActiveForProgramme($programme));
    }

    public function testMatchingSubcampEnrols(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $programme = $this->createProgramme($app, 'orange green', null, 5, subcamps: ['orange', 'green']);
        $leader = $this->createPaidGroupMember($app, 'tl', 'green');

        $service->enrol($leader, $programme->id);
    }

    public function testTroopMemberEnrolsThroughLeaderSubcamp(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $programme = $this->createProgramme($app, 'green only', null, 5, subcamps: ['green']);
        $leader = $this->createPaidGroupMember($app, 'tl', 'green');
        $member = $this->createPaidGroupMember($app, 'tp', null);
        $this->tieToTroop($app, $member, $leader);

        $service->enrol($this->getFreshParticipant($app, $member), $programme->id);
    }

    public function testParticipantWithoutSubcampRefusedOnlyByLimitedProgramme(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $limited = $this->createProgramme($app, 'limited', null, 5, subcamps: ['green']);
        $unlimited = $this->createProgramme(
            $app,
            'unlimited',
            null,
            5,
            '2099-06-06 10:00',
            '2099-06-06 12:00',
        );
        $ist = $this->createPaidIstWithEmail($app, 'no-subcamp-ist@example.com');
        $orphanMember = $this->createPaidGroupMember($app, 'tp', null);

        $this->assertRefusedWith('wrongSubcamp', fn () => $service->enrol($ist, $limited->id));
        $service->enrol($ist, $unlimited->id);
        $this->assertRefusedWith('wrongSubcamp', fn () => $service->enrol($orphanMember, $limited->id));
        $service->enrol($orphanMember, $unlimited->id);
    }

    public function testIstWithStaleSubcampRefusedByLimitedProgramme(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $programme = $this->createProgramme($app, 'green only', null, 5, subcamps: ['green']);
        $ist = $this->createPaidGroupMember($app, 'ist', 'green');

        $this->assertRefusedWith('wrongSubcamp', fn () => $service->enrol($ist, $programme->id));
    }

    public function testRoleIsCheckedBeforeSubcamp(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $programme = $this->createProgramme(
            $app,
            'tl orange',
            null,
            5,
            roles: [ParticipantRole::TroopLeader],
            subcamps: ['orange'],
        );
        $ist = $this->createPaidIstWithEmail($app, 'role-first-ist@example.com');

        $this->assertRefusedWith('wrongRole', fn () => $service->enrol($ist, $programme->id));
    }

    public function testAutoenrolledProgrammesAreFilteredBySubcamp(): void
    {
        $app = $this->getTestApp();
        $participantRepository = $this->getService($app, ParticipantRepository::class);
        $roles = [ParticipantRole::TroopLeader];
        $section = $this->createProgrammeSection($app->getContainer(), $this->getTestSlugEvent(
            $this->getService($app, EventRepository::class),
        ), 'Auto');
        $open = $this->createProgramme($app, 'open', $section, 5, roles: $roles, isAutoenrolled: true);
        $orange = $this->createProgramme(
            $app,
            'orange',
            $section,
            5,
            roles: $roles,
            isAutoenrolled: true,
            subcamps: ['orange'],
        );
        $green = $this->createProgramme(
            $app,
            'green',
            $section,
            5,
            roles: $roles,
            isAutoenrolled: true,
            subcamps: ['green'],
        );
        $orangeLeader = $this->createPaidGroupMember($app, 'tl', 'orange');
        $plainLeader = $this->createPaidGroupMember($app, 'tl', null);
        $namesOf = static fn (Participant $participant): array => array_values(array_map(
            static fn (Programme $programme): string => $programme->name,
            array_filter(
                [$open, $orange, $green],
                static fn (Programme $programme): bool => in_array(
                    $participant->id,
                    $participantRepository->findParticipantIdsForAutoenrolledProgramme($programme),
                    true,
                ),
            ),
        ));

        self::assertSame(['open', 'orange'], $namesOf($orangeLeader));
        self::assertSame(['open'], $namesOf($plainLeader));
    }

    public function testAdminAssignIgnoresSubcamp(): void
    {
        $app = $this->getTestApp();
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $programme = $this->createProgramme($app, 'orange only', null, 5, subcamps: ['orange']);
        $leader = $this->createPaidGroupMember($app, 'tl', 'green');

        $service->adminAssign($programme, $leader);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createServiceWithMetrics(App $app, Metrics $metrics): ProgrammeEnrolmentService
    {
        return new ProgrammeEnrolmentService(
            $this->getService($app, ProgrammeRepository::class),
            $this->getService($app, ProgrammeEnrolmentRepository::class),
            $this->getService($app, ParticipantRepository::class),
            $this->getService($app, UserRepository::class),
            $this->getService($app, OrderService::class),
            $this->getService($app, ProgrammePricing::class),
            $metrics,
            $this->getService($app, LoggerInterface::class),
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createRequiredSection(App $app): ProgrammeSection
    {
        return $this->createProgrammeSection(
            $app->getContainer(),
            $this->getService($app, EventRepository::class)->getOneBy(['slug' => self::TEST_EVENT_SLUG]),
            'workshops',
            true,
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createPaidGroupMember(App $app, string $role, ?string $subcamp): Participant
    {
        $participant = $this->createParticipantWithRole(
            $app->getContainer(),
            $role,
            $this->getService($app, EventRepository::class)->getOneBy(['slug' => self::TEST_EVENT_SLUG]),
        );
        $participant->subcamp = $subcamp;
        $this->getService($app, ParticipantRepository::class)->persist($participant);

        $userRepository = $this->getService($app, UserRepository::class);
        $user = $userRepository->get($participant->getUserButNotNull()->id);
        $user->status = UserStatus::Paid;
        $userRepository->persist($user);

        return $this->getFreshParticipant($app, $participant);
    }

    /**
     * @param App<ContainerInterface> $app
     * @param list<ParticipantRole>|null $roles
     * @param list<string> $subcamps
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
        array $subcamps = [],
    ): Programme {
        $programmeRepository = $this->getService($app, ProgrammeRepository::class);
        $eventRepository = $this->getService($app, EventRepository::class);

        $programme = new Programme();
        $programme->name = $name;
        $programme->description = 'description';
        $programme->start = DateTimeUtils::getDateTime($start);
        $programme->end = DateTimeUtils::getDateTime($end);
        $programme->capacity = $capacity;
        $programme->isAutoenrolled = $isAutoenrolled;
        $programme->event = $eventRepository->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $programme->section = $section
            ?? $this->createProgrammeSection($app->getContainer(), $programme->event);
        $programme->subcamps = $subcamps;
        $programme->roles = $roles
            ?? [ParticipantRole::Ist, ParticipantRole::TroopLeader, ParticipantRole::TroopParticipant];
        $programmeRepository->persist($programme);

        return $programme;
    }

    /**
     * @param App<ContainerInterface> $app
     * @param list<ParticipantRole>|null $roles
     */
    private function createStartedProgramme(
        App $app,
        string $name,
        ?array $roles = null,
        bool $isAutoenrolled = false,
    ): Programme {
        return $this->createProgramme($app, $name, null, 5, '-1 hour', '+1 hour', $roles, $isAutoenrolled);
    }

    /**
     * Another admin's change: the given entity keeps the old value.
     *
     * @param App<ContainerInterface> $app
     */
    private function switchAutoenrolledInDatabase(App $app, Programme $programme, bool $isAutoenrolled): void
    {
        $programmeRepository = $this->getService($app, ProgrammeRepository::class);
        $fresh = $programmeRepository->get($programme->id);
        $fresh->isAutoenrolled = $isAutoenrolled;
        $programmeRepository->persist($fresh);

        self::assertNotSame($isAutoenrolled, $programme->isAutoenrolled);
        self::assertSame($isAutoenrolled, $programmeRepository->get($programme->id)->isAutoenrolled);
    }

    /**
     * @param App<ContainerInterface> $app
     * @return list<int>
     */
    private function getEnrolledProgrammeIds(App $app, Participant $participant): array
    {
        return array_map(
            static fn (Programme $programme): int => $programme->id,
            $this->getService($app, ProgrammeRepository::class)->findActiveForParticipant($participant),
        );
    }

    private function assertStaleStatusRefused(UserStatus $databaseStatus, string $email): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);
        $programme = $this->createProgramme($app, 'stale workshop', null, 5);
        $ist = $this->createPaidIstWithEmail($app, $email);
        $userRepository = $this->getService($app, UserRepository::class);
        $freshUser = $userRepository->get($ist->getUserButNotNull()->id);
        self::assertTrue($userRepository->claimStatusChange($freshUser, UserStatus::Paid, $databaseStatus));
        self::assertNotSame($freshUser, $ist->getUserButNotNull());
        self::assertSame(UserStatus::Paid, $ist->getUserButNotNull()->status);

        $this->assertRefusedWith('notPaid', fn () => $service->enrol($ist, $programme->id));
        $this->assertRefusedWith('notPaid', fn () => $service->swap($ist, $programme->id, [PHP_INT_MAX]));
        self::assertSame(0, $this->getService($app, ProgrammeEnrolmentRepository::class)
            ->countActiveForProgramme($programme));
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
