<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Participant\Ist\IstRepository;
use kissj\Participant\Participant;
use kissj\Participant\TechnicalTeam\TechnicalTeamLeaderRepository;
use kissj\Participant\TechnicalTeam\TechnicalTeamParticipant;
use kissj\Participant\TechnicalTeam\TechnicalTeamParticipantRepository;
use kissj\User\UserRepository;
use kissj\User\UserRole;
use kissj\User\UserStatus;
use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tests\AppTestCase;
use Tests\Support\FollowedRequest;

class GuardRefusalTest extends AppTestCase
{
    private const string OPEN_LOG = 'User is trying to change data without open status';
    private const string LOCKED_LOG = 'User tried to access after-lock edit without locked status';
    private const string PAID_OR_CANCELLED_LOG = 'User is trying to access "paid or cancelled only" route'
        . ' without paid or cancelled status';

    public function testNotLoggedUserIsSentToLogin(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);

        $followed = $this->follow($app, 'dashboard', $event);

        $this->assertRefusedTo($app, $followed, $event, 'loginAskEmail', 'warning', 'flash.warning.notLogged');
    }

    public function testUserOfAnotherEventIsLoggedOutAndSentToLogin(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $otherEvent = $this->getTypedTestEvent($app, 'default', 'guard-refusal-other-event');
        $this->logIn($this->createParticipantWithRole($app->getContainer(), 'ist', $otherEvent));

        $followed = $this->follow($app, 'dashboard', $event);

        $this->assertRefusedTo($app, $followed, $event, 'loginAskEmail', 'warning', 'flash.warning.wrongEvent');
        self::assertSame(
            [['type' => 'warning', 'message' => $this->translate($app, 'flash.warning.wrongEvent')]],
            $followed->shownMessages,
        );
        self::assertArrayNotHasKey('user', $_SESSION);
    }

    public function testAdminOutOfScopeIsSentToAdminDashboard(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $this->loginAdminForEvent($app, $event, UserRole::IstAdmin);

        $followed = $this->follow($app, 'admin-show-approving', $event);

        $this->assertRefusedTo($app, $followed, $event, 'admin-dashboard', 'error', 'flash.error.adminOnly');
    }

    public function testParticipantOnAdminRouteIsSentToDashboard(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $this->logIn($this->createParticipantWithRole($app->getContainer(), 'ist', $event));

        $followed = $this->follow($app, 'admin-dashboard', $event);

        $this->assertRefusedTo($app, $followed, $event, 'dashboard', 'error', 'flash.error.adminOnly');
        self::assertSame(
            [['type' => 'error', 'message' => $this->translate($app, 'flash.error.adminOnly')]],
            $followed->shownMessages,
        );
    }

    public function testProgrammeAdminOnAdminRouteIsSentToProgrammes(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $this->loginAdminForEvent($app, $event, UserRole::ProgrammeAdmin);

        $followed = $this->follow($app, 'admin-dashboard', $event);

        $this->assertRefusedTo($app, $followed, $event, 'admin-programmes', 'error', 'flash.error.adminOnly');
        self::assertSame(
            [['type' => 'error', 'message' => $this->translate($app, 'flash.error.adminOnly')]],
            $followed->shownMessages,
        );
    }

    public function testAdminWithoutProgrammeRightsIsSentToAdminDashboard(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $this->loginAdminForEvent($app, $event, UserRole::IstAdmin);

        $followed = $this->follow($app, 'admin-programmes', $event);

        $this->assertRefusedTo(
            $app,
            $followed,
            $event,
            'admin-dashboard',
            'error',
            'flash.error.programmeAdminOnly',
        );
    }

    public function testNonPatrolLeaderIsSentToDashboard(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $this->logIn($this->createParticipantWithRole($app->getContainer(), 'ist', $event));

        $followed = $this->follow($app, 'pl-showCloseRegistration', $event);

        $this->assertRefusedTo($app, $followed, $event, 'dashboard', 'error', 'flash.error.plOnly');
    }

    public function testNonTroopLeaderIsSentToDashboard(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $this->logIn($this->createParticipantWithRole($app->getContainer(), 'pl', $event));

        $followed = $this->follow($app, 'tie-tp-by-tl', $event, 'POST', ['tieCode' => 'any']);

        $this->assertRefusedTo($app, $followed, $event, 'dashboard', 'error', 'flash.error.tlOnly');
    }

    public function testNonTroopParticipantIsSentToDashboard(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $this->logIn($this->createParticipantWithRole($app->getContainer(), 'pl', $event));

        $followed = $this->follow($app, 'tie-tp-by-tp', $event, 'POST', ['tieCode' => 'any']);

        $this->assertRefusedTo($app, $followed, $event, 'dashboard', 'error', 'flash.error.tpOnly');
    }

    public function testNonTechnicalTeamLeaderIsSentToDashboard(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $this->logIn($this->createParticipantWithRole($app->getContainer(), 'ist', $event));

        $followed = $this->follow($app, 'ttl-addParticipant', $event, 'POST', ['firstName' => 'Intruder']);

        $this->assertRefusedTo($app, $followed, $event, 'dashboard', 'error', 'flash.error.ttlOnly');
    }

    public function testPatrolLeaderCannotShowParticipantOfAnotherPatrol(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $leader = $this->createParticipantWithRole($app->getContainer(), 'pl', $event);
        $otherLeader = $this->createParticipantWithRole($app->getContainer(), 'pl', $event);
        $foreignMember = $this->createParticipantWithRole($app->getContainer(), 'pp', $event);
        $this->tieToPatrol($app, $foreignMember, $otherLeader);
        $this->logIn($leader);

        $followed = $this->follow(
            $app,
            'p-show',
            $event,
            routeArguments: ['participantId' => (string)$foreignMember->id],
        );

        $this->assertRefusedTo($app, $followed, $event, 'dashboard', 'error', 'flash.error.wrongPatrol');
    }

    public function testTroopLeaderCannotShowParticipantOfAnotherTroop(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $leader = $this->createParticipantWithRole($app->getContainer(), 'tl', $event);
        $otherLeader = $this->createParticipantWithRole($app->getContainer(), 'tl', $event);
        $foreignMember = $this->createParticipantWithRole($app->getContainer(), 'tp', $event);
        $this->tieToTroop($app, $foreignMember, $otherLeader);
        $this->logIn($leader);

        $followed = $this->follow(
            $app,
            'tp-show',
            $event,
            routeArguments: ['participantId' => (string)$foreignMember->id],
        );

        $this->assertRefusedTo($app, $followed, $event, 'dashboard', 'error', 'flash.error.wrongTroop');
    }

    public function testTechnicalTeamLeaderCannotShowMemberOfAnotherTeam(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $leader = $this->createParticipantWithRole($app->getContainer(), 'ttl', $event);
        $otherLeader = $this->createParticipantWithRole($app->getContainer(), 'ttl', $event);
        $foreignMember = $this->createTechnicalTeamMember($app, $otherLeader);
        $this->logIn($leader);

        $followed = $this->follow(
            $app,
            'ttp-show',
            $event,
            routeArguments: ['participantId' => (string)$foreignMember->id],
        );

        $this->assertRefusedTo($app, $followed, $event, 'dashboard', 'error', 'flash.error.wrongTechnicalTeam');
    }

    public function testTroopParticipantIsNotALeaderOfTheirTroop(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $leader = $this->createParticipantWithRole($app->getContainer(), 'tl', $event);
        $member = $this->createParticipantWithRole($app->getContainer(), 'tp', $event);
        $this->tieToTroop($app, $member, $leader);
        $this->logIn($member);

        $followed = $this->follow($app, 'tp-show', $event, routeArguments: ['participantId' => (string)$member->id]);

        $this->assertRefusedTo($app, $followed, $event, 'dashboard', 'error', 'flash.error.notLeader');
    }

    public function testBadgesAreRefusedOnEventTypeWithoutBadges(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTypedTestEvent($app, 'korbo', 'guard-refusal-korbo');
        $this->loginAdminForEvent($app, $event);

        $followed = $this->follow($app, 'admin-badges-form', $event);

        $this->assertRefusedTo($app, $followed, $event, 'admin-dashboard', 'error', 'flash.error.badgesNotAllowed');
    }

    public function testSubcampAssignmentIsRefusedOnEventTypeWithoutIt(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->loginAdminForEvent($app, $event);

        $followed = $this->follow($app, 'admin-subcamp-assignment', $event);

        $this->assertRefusedTo(
            $app,
            $followed,
            $event,
            'admin-dashboard',
            'error',
            'flash.error.subcampAssignmentNotAllowed',
        );
    }

    public function testOwnerTransferIsRefusedOnEventTypeWithoutIt(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $this->logIn($this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid));

        $followed = $this->follow($app, 'showTransferTicket', $event);

        $this->assertRefusedTo(
            $app,
            $followed,
            $event,
            'dashboard',
            'error',
            'flash.error.ownerTransferNotAllowed',
        );
    }

    public function testFoodStatsAreRefusedOnEventTypeWithoutThem(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTypedTestEvent($app, 'korbo', 'guard-refusal-korbo');
        $this->loginAdminForEvent($app, $event);

        $followed = $this->follow($app, 'admin-food-stats', $event);

        $this->assertRefusedTo(
            $app,
            $followed,
            $event,
            'admin-dashboard',
            'warning',
            'flash.warning.foodStatsNotAllowed',
        );
    }

    public function testOpenStatusIsRequiredForChangingDetails(): void
    {
        $this->expectLog(Level::Warning, self::OPEN_LOG);
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $this->logIn($this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Closed));

        $followed = $this->follow($app, 'showDetailsChangeable', $event);

        $this->assertRefusedTo($app, $followed, $event, 'dashboard', 'error', 'flash.error.openStatusRequired');
    }

    public function testLockedStatusIsRequiredForChangingDetailsAfterLock(): void
    {
        $this->expectLog(Level::Warning, self::LOCKED_LOG);
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $this->logIn($this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Open));

        $followed = $this->follow($app, 'showDetailsChangeableAfterLock', $event);

        $this->assertRefusedTo($app, $followed, $event, 'dashboard', 'error', 'flash.error.lockedStatusRequired');
    }

    public function testPaidStatusIsRequiredForTicketTransfer(): void
    {
        $app = $this->getTestApp();
        $event = $this->getOwnerTransferEvent($app);
        $this->logIn($this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved));

        $followed = $this->follow($app, 'showTransferTicket', $event);

        $this->assertRefusedTo($app, $followed, $event, 'dashboard', 'error', 'flash.error.paidStatusRequired');
    }

    public function testPaidOrCancelledStatusIsRequiredForReceipt(): void
    {
        $this->expectLog(Level::Warning, self::PAID_OR_CANCELLED_LOG);
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $this->logIn($this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved));

        $followed = $this->follow($app, 'downloadReceipt', $event);

        $this->assertRefusedTo(
            $app,
            $followed,
            $event,
            'dashboard',
            'error',
            'flash.error.paidOrCancelledStatusRequired',
        );
    }

    public function testOwnerTransferIsRefusedOnceTheEventHasStarted(): void
    {
        $app = $this->getTestApp();
        $event = $this->getOwnerTransferEvent($app);
        $this->mutateEventForTest($app->getContainer(), $event, [
            'startDay' => DateTimeUtils::getDateTime('-1 day'),
        ]);
        $this->logIn($this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid));

        $followed = $this->follow($app, 'showTransferTicket', $event);

        $this->assertRefusedTo(
            $app,
            $followed,
            $event,
            'dashboard',
            'warning',
            'flash.error.ownerTransferAfterEventStart',
        );
    }

    public function testLoggedInUserOnLoginPageIsSentToDashboard(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $this->logIn($this->createParticipantWithRole($app->getContainer(), 'ist', $event));

        $followed = $this->follow($app, 'loginAskEmail', $event);

        $this->assertRefusedTo($app, $followed, $event, 'dashboard', 'warning', 'flash.warning.loggedIn');
    }

    public function testRoleOfClosedParticipantCannotBeChosen(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $this->logIn($this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Closed));

        $followed = $this->follow($app, 'chooseRole', $event);

        $this->assertRefusedTo($app, $followed, $event, 'dashboard', 'warning', 'flash.warning.roleChoosed');
    }

    public function testUserWithoutRoleIsSentToChooseRole(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $_SESSION['user'] = ['id' => $this->createUser($app, $event, UserStatus::WithoutRole)->id];

        $followed = $this->follow($app, 'dashboard', $event);

        $this->assertRefusedTo($app, $followed, $event, 'chooseRole', 'info', 'flash.info.chooseRoleNeeded');
    }

    public function testUnknownFileIsRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $this->logIn($this->createParticipantWithRole($app->getContainer(), 'ist', $event));

        $followed = $this->follow($app, 'show-file', $event, routeArguments: ['filename' => md5(random_bytes(16))]);

        $this->assertRefusedTo($app, $followed, $event, 'dashboard', 'error', 'flash.error.fileNotFound');
    }

    public function testFileOfAnotherParticipantIsRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $filename = md5(random_bytes(16));
        $owner = $this->createParticipantWithRole($app->getContainer(), 'ist', $event);
        $istRepository = $this->getService($app, IstRepository::class);
        $ist = $istRepository->get($owner->id);
        $ist->setUploadedFile('parentalConsent', $filename, 'original.pdf', 'application/pdf');
        $istRepository->persist($ist);
        $this->logIn($this->createParticipantWithRole($app->getContainer(), 'ist', $event));

        $followed = $this->follow($app, 'show-file', $event, routeArguments: ['filename' => $filename]);

        $this->assertRefusedTo($app, $followed, $event, 'dashboard', 'error', 'flash.error.fileNotFound');
    }

    public function testAnonymousApiRequestIsRefusedAsNotLogged(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);

        $response = $this->handleApi($app, 'admin-approve-json', $event, ['participantId' => '1']);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame(
            ['error' => 'notLogged', 'message' => $this->translate($app, 'flash.warning.notLogged')],
            $this->decodeJson($response),
        );
        self::assertSame([], $_SESSION['flashMessages'] ?? []);
    }

    public function testApiRequestOfAnotherEventIsRefusedAndLoggedOut(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $otherEvent = $this->getTypedTestEvent($app, 'default', 'guard-refusal-other-event');
        $this->logIn($this->createParticipantWithRole($app->getContainer(), 'ist', $otherEvent));

        $response = $this->handleApi($app, 'admin-approve-json', $event, ['participantId' => '1']);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame(
            ['error' => 'wrongEvent', 'message' => $this->translate($app, 'flash.warning.wrongEvent')],
            $this->decodeJson($response),
        );
        self::assertArrayNotHasKey('user', $_SESSION);
        self::assertSame([], $_SESSION['flashMessages'] ?? []);
    }

    public function testParticipantOnAdminApiRouteIsRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $participant = $this->createParticipantWithRole($app->getContainer(), 'ist', $event);
        $this->logIn($participant);

        $response = $this->handleApi($app, 'admin-change-note', $event, ['participantId' => (string)$participant->id]);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(
            ['error' => 'adminOnly', 'message' => $this->translate($app, 'flash.error.adminOnly')],
            $this->decodeJson($response),
        );
        self::assertSame([], $_SESSION['flashMessages'] ?? []);
    }

    public function testParticipantOnProgrammeAdminApiRouteIsRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $participant = $this->createParticipantWithRole($app->getContainer(), 'ist', $event);
        $this->logIn($participant);

        $response = $this->handleApi(
            $app,
            'admin-programme-assign-json',
            $event,
            ['programmeId' => '1', 'participantId' => (string)$participant->id],
        );

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(
            ['error' => 'programmeAdminOnly', 'message' => $this->translate($app, 'flash.error.programmeAdminOnly')],
            $this->decodeJson($response),
        );
        self::assertSame([], $_SESSION['flashMessages'] ?? []);
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function rejectedStatusProvider(): iterable
    {
        yield 'open rejects paid' => [
            'showDetailsChangeable',
            'paid',
            'flash.error.openStatusRequired',
            self::OPEN_LOG,
        ];
        yield 'locked rejects cancelled' => [
            'showDetailsChangeableAfterLock',
            'cancelled',
            'flash.error.lockedStatusRequired',
            self::LOCKED_LOG,
        ];
    }

    #[DataProvider('rejectedStatusProvider')]
    public function testStatusGuardRejectsStatus(
        string $routeName,
        string $status,
        string $translationKey,
        string $logMessage,
    ): void {
        $this->expectLog(Level::Warning, $logMessage);
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $this->logIn($this->createParticipantWithStatus($app, 'ist', $event, UserStatus::from($status)));

        $followed = $this->follow($app, $routeName, $event);

        $this->assertRefusedTo($app, $followed, $event, 'dashboard', 'error', $translationKey);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function allowedStatusProvider(): iterable
    {
        yield 'open allows open' => ['showDetailsChangeable', 'open'];
        yield 'locked allows closed' => ['showDetailsChangeableAfterLock', 'closed'];
        yield 'locked allows approved' => ['showDetailsChangeableAfterLock', 'approved'];
        yield 'locked allows paid' => ['showDetailsChangeableAfterLock', 'paid'];
    }

    #[DataProvider('allowedStatusProvider')]
    public function testStatusGuardAllowsStatus(string $routeName, string $status): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $this->logIn($this->createParticipantWithStatus($app, 'ist', $event, UserStatus::from($status)));

        $followed = $this->follow($app, $routeName, $event);

        $this->assertReachedPage($app, $followed, $event, $routeName);
    }

    #[DataProvider('allowedReceiptStatusProvider')]
    public function testReceiptGuardLetsStatusThroughToController(string $status): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $this->logIn($this->createParticipantWithStatus($app, 'ist', $event, UserStatus::from($status)));

        $followed = $this->follow($app, 'downloadReceipt', $event);

        self::assertSame(200, $followed->response->getStatusCode());
        self::assertSame([
            ['type' => 'error', 'message' => $this->translate($app, 'flash.error.receiptNotAllowed')],
        ], $followed->shownMessages);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function allowedReceiptStatusProvider(): iterable
    {
        yield 'paid or cancelled allows paid' => ['paid'];
        yield 'paid or cancelled allows cancelled' => ['cancelled'];
    }

    /**
     * @return iterable<
     *     string,
     *     array{string, string, string, array<string, string>, string, string, array<string, string>}
     * >
     */
    public static function matchingRoleProvider(): iterable
    {
        yield 'patrol leader' => [
            'pl',
            'pl-showCloseRegistration',
            'GET',
            [],
            'warning',
            'flash.warning.plTooFewParticipants',
            ['%minimalPatrolParticipantsCount%' => '2'],
        ];
        yield 'troop leader' => [
            'tl',
            'tie-tp-by-tl',
            'POST',
            ['tieCode' => 'any'],
            'warning',
            'flash.warning.wrongTieCodeForTroopParticipant',
            [],
        ];
        yield 'troop participant' => [
            'tp',
            'tie-tp-by-tp',
            'POST',
            ['tieCode' => 'any'],
            'warning',
            'flash.warning.wrongTieCodeForTroopLeader',
            [],
        ];
        yield 'technical team leader' => [
            'ttl',
            'ttl-addParticipant',
            'POST',
            ['firstName' => 'Member'],
            'success',
            'flash.success.detailsSaved',
            [],
        ];
    }

    /**
     * @param array<string, string> $body
     * @param array<string, string> $translationParams
     */
    #[DataProvider('matchingRoleProvider')]
    public function testRoleGuardLetsMatchingRoleThroughToController(
        string $role,
        string $routeName,
        string $method,
        array $body,
        string $type,
        string $translationKey,
        array $translationParams,
    ): void {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $this->logIn($this->createParticipantWithRole($app->getContainer(), $role, $event));

        $followed = $this->follow($app, $routeName, $event, $method, $body);

        self::assertSame(200, $followed->response->getStatusCode(), implode(' -> ', $followed->paths));
        self::assertContains(
            [
                'type' => $type,
                'message' => $this->getService($app, TranslatorInterface::class)
                    ->trans($translationKey, $translationParams),
            ],
            $followed->shownMessages,
            implode(' -> ', $followed->paths),
        );
    }

    public function testBadgesAreAllowedOnEventTypeWithBadges(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $this->loginAdminForEvent($app, $event);

        $followed = $this->follow($app, 'admin-badges-form', $event);

        $this->assertReachedPage($app, $followed, $event, 'admin-badges-form');
    }

    public function testOwnerTransferPageIsShownToPaidParticipant(): void
    {
        $app = $this->getTestApp();
        $event = $this->getOwnerTransferEvent($app);
        $this->logIn($this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid));

        $followed = $this->follow($app, 'showTransferTicket', $event);

        $this->assertReachedPage($app, $followed, $event, 'showTransferTicket');
    }

    public function testDoubleSubmittedCloseRegistrationIsRefusedForClosedUser(): void
    {
        $this->expectLog(Level::Warning, self::OPEN_LOG);
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Closed);
        $this->logIn($participant);

        $followed = $this->follow($app, 'confirmCloseRegistration', $event, 'POST');

        $this->assertRefusedTo($app, $followed, $event, 'dashboard', 'error', 'flash.error.openStatusRequired');
        self::assertSame(
            UserStatus::Closed,
            $this->getService($app, UserRepository::class)->get($participant->getUserButNotNull()->id)->status,
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function getTestEvent(App $app): Event
    {
        return $this->getTestSlugEvent($this->getService($app, EventRepository::class));
    }

    private function logIn(Participant $participant): void
    {
        $_SESSION['user'] = ['id' => $participant->getUserButNotNull()->id];
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createTechnicalTeamMember(App $app, Participant $leader): TechnicalTeamParticipant
    {
        $member = new TechnicalTeamParticipant();
        $member->technicalTeamLeader = $this->getService($app, TechnicalTeamLeaderRepository::class)
            ->get($leader->id);
        $member->firstName = 'Member';
        $member->lastName = 'Foreign';
        $this->getService($app, TechnicalTeamParticipantRepository::class)->persist($member);

        return $member;
    }

    /**
     * @param App<ContainerInterface> $app
     * @param array<string, string> $body
     * @param array<string, string> $routeArguments
     */
    private function follow(
        App $app,
        string $routeName,
        Event $event,
        string $method = 'GET',
        array $body = [],
        array $routeArguments = [],
    ): FollowedRequest {
        $path = $this->urlFor($app, $routeName, $event, $routeArguments);

        return $this->requestFollowingRedirects($this->createRequest($path, $method, $body), 6);
    }

    /**
     * @param App<ContainerInterface> $app
     * @param array<string, string> $routeArguments
     */
    private function handleApi(App $app, string $routeName, Event $event, array $routeArguments): ResponseInterface
    {
        $path = $this->urlFor($app, $routeName, $event, $routeArguments);

        return $this->getTestApp(false)->handle($this->createRequest($path, 'POST'));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function assertReachedPage(App $app, FollowedRequest $followed, Event $event, string $routeName): void
    {
        $trace = implode(' -> ', $followed->paths);
        self::assertSame(200, $followed->response->getStatusCode(), $trace);
        self::assertSame($this->urlFor($app, $routeName, $event), $followed->finalPath(), $trace);
        self::assertSame([], $followed->shownMessages, $trace);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function assertRefusedTo(
        App $app,
        FollowedRequest $followed,
        Event $event,
        string $routeName,
        string $type,
        string $translationKey,
    ): void {
        $trace = implode(' -> ', $followed->paths);
        self::assertSame(200, $followed->response->getStatusCode(), $trace);
        self::assertSame($this->urlFor($app, $routeName, $event), $followed->finalPath(), $trace);
        self::assertContains(
            ['type' => $type, 'message' => $this->translate($app, $translationKey)],
            $followed->shownMessages,
            $trace,
        );
        self::assertSame([], $_SESSION['flashMessages'] ?? []);
    }
}
