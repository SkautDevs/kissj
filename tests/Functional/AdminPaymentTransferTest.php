<?php

declare(strict_types=1);

namespace Tests\Functional;

use Exception;
use kissj\Application\DateTimeUtils;
use kissj\Authorization\RefusalException;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Mailer\Mailer;
use kissj\Order\OrderService;
use kissj\Participant\Admin\AdminPaymentController;
use kissj\Participant\Admin\PaymentTransferService;
use kissj\Participant\Ist\IstRepository;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantRole;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentService;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeEnrolmentRepository;
use kissj\Programme\ProgrammeEnrolmentService;
use kissj\Programme\ProgrammeRepository;
use kissj\Telemetry\Metrics;
use kissj\User\User;
use kissj\User\UserRepository;
use kissj\User\UserService;
use kissj\User\UserStatus;
use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Slim\App;
use Slim\Psr7\Response;
use Slim\Routing\RouteContext;
use Tests\AppTestCase;

class AdminPaymentTransferTest extends AppTestCase
{
    public function testTransferPaymentMovesMoneyAndStatusesViaAdminController(): void
    {
        $app = $this->getTestApp();
        $event = $this->getService($app, EventRepository::class)->get(1);
        $this->initializeMailerSettings($app, $event);

        $userRepository = $this->getService($app, UserRepository::class);
        $participantRepository = $this->getService($app, ParticipantRepository::class);
        $paymentService = $this->getService($app, PaymentService::class);

        $giver = $this->createIst($app, $event);
        $giverPayment = $paymentService->createAndPersistNewEventPayment(
            $participantRepository->getParticipantFromUser($giver),
        );
        $paymentService->confirmPayment($giverPayment);

        $recipient = $this->createIst($app, $event);
        $recipient->status = UserStatus::Approved;
        $userRepository->persist($recipient);

        $sentTo = $this->captureSentMessageRecipients($app);

        $controller = $this->getService($app, AdminPaymentController::class);
        $request = $this->routedRequest($app, $event)->withParsedBody([
            'emailFrom' => $giver->email,
            'emailTo' => $recipient->email,
        ]);

        $response = $controller->transferPayment($request, new Response(), $event);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame(UserStatus::Open, $userRepository->get($giver->id)->status);
        self::assertSame(UserStatus::Paid, $userRepository->get($recipient->id)->status);

        // deferred mail runs only after the commit, and both sides get notified
        self::assertCount(2, $sentTo);
        self::assertContains($giver->email, $sentTo->getArrayCopy());
        self::assertContains($recipient->email, $sentTo->getArrayCopy());
    }

    public function testTransferPaymentFailsGracefullyWhenGiverHasNoPaidPayment(): void
    {
        $app = $this->getTestApp();
        $event = $this->getService($app, EventRepository::class)->get(1);
        $this->initializeMailerSettings($app, $event);

        $userRepository = $this->getService($app, UserRepository::class);

        $giver = $this->createIst($app, $event);
        $giver->status = UserStatus::Paid;
        $userRepository->persist($giver);

        $recipient = $this->createIst($app, $event);
        $recipient->status = UserStatus::Approved;
        $userRepository->persist($recipient);

        $app = $this->loginAdminForEvent($app, $event);
        $sentTo = $this->captureSentMessageRecipients($app);
        $this->expectLog(Level::Warning, 'Refused payment transfer');

        $response = $app->handle($this->createRequest(
            '/v2/event/' . $event->slug . '/admin/payments/transferPayment',
            'POST',
            ['emailFrom' => $giver->email, 'emailTo' => $recipient->email],
        ));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame($this->urlFor($app, 'landing', $event), $response->getHeaderLine('Location'));
        $flashed = $this->flashed($app);
        self::assertContains($this->translate($app, 'flash.error.transferFailed'), $flashed);
        self::assertNotContains($this->translate($app, 'flash.warning.senderHasNoPayment'), $flashed);

        // the refused transfer left both statuses untouched
        self::assertSame(UserStatus::Paid, $userRepository->get($giver->id)->status);
        self::assertSame(UserStatus::Approved, $userRepository->get($recipient->id)->status);

        // nothing was transferred, so nobody was notified
        self::assertCount(0, $sentTo);
    }

    public function testLockInIdOrderLocksLowerIdFirst(): void
    {
        $app = $this->getTestApp();
        $event = $this->getService($app, EventRepository::class)->get(1);
        $participantRepository = $this->getService($app, ParticipantRepository::class);
        $first = $participantRepository->getParticipantFromUser($this->createIst($app, $event));
        $second = $participantRepository->getParticipantFromUser($this->createIst($app, $event));
        self::assertLessThan($second->id, $first->id);

        $repository = $this->getMockBuilder(ParticipantRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['lockRow'])
            ->getMock();
        $lockedIds = [];
        $repository->expects(self::exactly(2))->method('lockRow')
            ->willReturnCallback(static function (int $id) use (&$lockedIds): void {
                $lockedIds[] = $id;
            });

        $repository->lockInIdOrder($second, $first);

        self::assertSame([$first->id, $second->id], $lockedIds);
    }

    public function testTransferLocksBothParticipantsBeforeStatusChange(): void
    {
        $app = $this->getTestApp();
        $event = $this->getService($app, EventRepository::class)->get(1);
        $this->initializeMailerSettings($app, $event);
        $userRepository = $this->getService($app, UserRepository::class);
        $participantRepository = $this->getService($app, ParticipantRepository::class);
        $paymentService = $this->getService($app, PaymentService::class);

        $giver = $this->createIst($app, $event);
        $paymentService->confirmPayment($paymentService->createAndPersistNewEventPayment(
            $participantRepository->getParticipantFromUser($giver),
        ));
        $recipient = $this->createIst($app, $event);
        $recipient->status = UserStatus::Approved;
        $userRepository->persist($recipient);
        $giverParticipant = $participantRepository->getParticipantFromUser($giver);

        $lockingRepository = $this->createMock(ParticipantRepository::class);
        $recipientParticipant = $participantRepository->getParticipantFromUser($recipient);
        $lockingRepository->expects(self::once())
            ->method('lockInIdOrder')
            ->with($giverParticipant, $recipientParticipant)
            ->willThrowException(new RuntimeException('locked first'));
        $service = new PaymentTransferService(
            $userRepository,
            $lockingRepository,
            $this->getService($app, PaymentRepository::class),
            $this->getService($app, PaymentService::class),
            $this->getService($app, Mailer::class),
            $this->getService($app, OrderService::class),
            $this->getService($app, LoggerInterface::class),
            $this->getService($app, Metrics::class),
            $this->getService($app, ProgrammeEnrolmentService::class),
        );

        try {
            $service->transferPayment($giverParticipant, $recipientParticipant);
            self::fail('Both participant locks must run before any status change');
        } catch (RuntimeException $exception) {
            self::assertSame('locked first', $exception->getMessage());
        }

        self::assertSame(UserStatus::Paid, $userRepository->get($giver->id)->status);
    }

    public function testTransferRollsBackStatusesAndNotifiesNobodyWhenALateStepFails(): void
    {
        $app = $this->getTestApp();
        $event = $this->getService($app, EventRepository::class)->get(1);
        $this->initializeMailerSettings($app, $event);

        $userRepository = $this->getService($app, UserRepository::class);
        $participantRepository = $this->getService($app, ParticipantRepository::class);
        $paymentService = $this->getService($app, PaymentService::class);

        $giver = $this->createIst($app, $event);
        $paymentService->confirmPayment($paymentService->createAndPersistNewEventPayment(
            $participantRepository->getParticipantFromUser($giver),
        ));

        $recipient = $this->createIst($app, $event);
        $recipient->status = UserStatus::Approved;
        $userRepository->persist($recipient);

        $failingPaymentRepository = self::createStub(PaymentRepository::class);
        $failingPaymentRepository->method('persist')
            ->willThrowException(new RuntimeException('payment move failed'));
        $service = new PaymentTransferService(
            $userRepository,
            $participantRepository,
            $failingPaymentRepository,
            $paymentService,
            $this->getService($app, Mailer::class),
            $this->getService($app, OrderService::class),
            $this->getService($app, LoggerInterface::class),
            $this->getService($app, Metrics::class),
            $this->getService($app, ProgrammeEnrolmentService::class),
        );

        $sentTo = $this->captureSentMessageRecipients($app);

        $thrown = null;
        try {
            $service->transferPayment(
                $participantRepository->getParticipantFromUser($giver),
                $participantRepository->getParticipantFromUser($recipient),
            );
        } catch (Exception $exception) {
            $thrown = $exception;
        }

        self::assertNotInstanceOf(RefusalException::class, $thrown);
        self::assertInstanceOf(RuntimeException::class, $thrown);
        self::assertSame('payment move failed', $thrown->getMessage());

        // the claimStatusChange writes were rolled back with the transaction
        self::assertSame(UserStatus::Paid, $userRepository->get($giver->id)->status);
        self::assertSame(UserStatus::Approved, $userRepository->get($recipient->id)->status);

        self::assertCount(0, $sentTo);
    }

    public function testAdminTransferStillWorksAfterEventStarted(): void
    {
        $app = $this->getTestApp();
        $container = $app->getContainer();
        $event = $this->getService($app, EventRepository::class)->get(1);
        $this->mutateEventForTest($container, $event, [
            'startDay' => DateTimeUtils::getDateTime('-1 day'),
        ]);
        $this->initializeMailerSettings($app, $event);

        $userRepository = $this->getService($app, UserRepository::class);
        $participantRepository = $this->getService($app, ParticipantRepository::class);
        $paymentService = $this->getService($app, PaymentService::class);

        $giver = $this->createIst($app, $event);
        $giverPayment = $paymentService->createAndPersistNewEventPayment(
            $participantRepository->getParticipantFromUser($giver),
        );
        $paymentService->confirmPayment($giverPayment);

        $recipient = $this->createIst($app, $event);
        $recipient->status = UserStatus::Approved;
        $userRepository->persist($recipient);

        $this->captureSentMessageRecipients($app);

        $controller = $this->getService($app, AdminPaymentController::class);
        $request = $this->routedRequest($app, $event)->withParsedBody([
            'emailFrom' => $giver->email,
            'emailTo' => $recipient->email,
        ]);

        // admins reach transferPayment through AdminPaymentController, never through
        // OwnerTicketTransferAllowedOnlyMiddleware, so the start-day cut-off must not apply
        $response = $controller->transferPayment($request, new Response(), $event);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame(UserStatus::Open, $userRepository->get($giver->id)->status);
        self::assertSame(UserStatus::Paid, $userRepository->get($recipient->id)->status);
    }

    #[DataProvider('paidProgrammesProvider')]
    public function testTransferPageExplainsPaidProgrammesOnlyWhereTheyExist(string $eventType, int $expected): void
    {
        $app = $this->getTestApp();
        $event = $this->getTypedTestEvent($app, $eventType, 'transfer-page-' . $eventType);

        $response = $this->loginAdminForEvent($app, $event)->handle($this->createRequest(
            $this->urlFor($app, 'admin-show-transfer-payment', $event),
        )->withQueryParams(['emailFrom' => 'from@example.com', 'emailTo' => 'to@example.com']));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($expected, substr_count(
            (string)$response->getBody(),
            $this->translate($app, 'transferPayment-admin.sellerPaidProgrammesInfo'),
        ));
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function paidProgrammesProvider(): array
    {
        return [
            'paid programmes allowed' => ['navigamus', 1],
            'paid programmes not allowed' => ['default', 0],
        ];
    }

    public function testTransferFreesProgrammeEnrolmentsOfSender(): void
    {
        $app = $this->getTestApp();
        $event = $this->getService($app, EventRepository::class)->get(1);
        $this->initializeMailerSettings($app, $event);

        $userRepository = $this->getService($app, UserRepository::class);
        $participantRepository = $this->getService($app, ParticipantRepository::class);
        $paymentService = $this->getService($app, PaymentService::class);

        $giver = $this->createIst($app, $event);
        $giverParticipant = $participantRepository->getParticipantFromUser($giver);
        $paymentService->confirmPayment($paymentService->createAndPersistNewEventPayment($giverParticipant));

        $recipient = $this->createIst($app, $event);
        $recipient->status = UserStatus::Approved;
        $userRepository->persist($recipient);

        $programme = $this->createProgramme($app, $event);
        $this->getService($app, ProgrammeEnrolmentService::class)->adminAssign($programme, $giverParticipant);
        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);
        self::assertSame(1, $enrolmentRepository->countActiveForProgramme($programme));

        $this->captureSentMessageRecipients($app);

        $controller = $this->getService($app, AdminPaymentController::class);
        $request = $this->routedRequest($app, $event)->withParsedBody([
            'emailFrom' => $giver->email,
            'emailTo' => $recipient->email,
        ]);

        $controller->transferPayment($request, new Response(), $event);

        self::assertSame(UserStatus::Paid, $userRepository->get($recipient->id)->status);
        self::assertSame([], $enrolmentRepository->findActiveForParticipant($giverParticipant));
        $recipientParticipant = $participantRepository->getParticipantFromUser($recipient);
        self::assertSame([], $enrolmentRepository->findActiveForParticipant($recipientParticipant));
        self::assertSame(0, $enrolmentRepository->countActiveForProgramme($programme));
    }

    public function testTroopLeaderTransferMovesTheSubcampWithTheTroop(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $this->initializeMailerSettings($app, $event);
        $participantRepository = $this->getService($app, ParticipantRepository::class);
        $paymentService = $this->getService($app, PaymentService::class);

        $giver = $this->createParticipantWithRole($app->getContainer(), 'tl', $event);
        $giver->subcamp = 'orange';
        $participantRepository->persist($giver);
        $troopParticipant = $this->createParticipantWithRole($app->getContainer(), 'tp', $event);
        $this->tieToTroop($app, $troopParticipant, $giver);
        $paymentService->confirmPayment($paymentService->createAndPersistNewEventPayment($giver));
        $recipient = $this->createParticipantWithRole($app->getContainer(), 'tl', $event);
        $recipientUser = $recipient->getUserButNotNull();
        $recipientUser->status = UserStatus::Approved;
        $this->getService($app, UserRepository::class)->persist($recipientUser);
        $this->captureSentMessageRecipients($app);

        $this->getService($app, PaymentTransferService::class)->transferPayment(
            $this->getFreshParticipant($app, $giver),
            $this->getFreshParticipant($app, $recipient),
        );

        self::assertNull($this->getFreshParticipant($app, $giver)->subcamp);
        self::assertSame('orange', $this->getFreshParticipant($app, $recipient)->subcamp);
        self::assertSame('orange', $this->getFreshParticipant($app, $troopParticipant)->getGroupSubcamp());
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createProgramme(App $app, Event $event): Programme
    {
        $programme = new Programme();
        $programme->name = 'transfer programme';
        $programme->description = 'description';
        $programme->start = DateTimeUtils::getDateTime('2027-06-03 10:00');
        $programme->end = DateTimeUtils::getDateTime('2027-06-03 12:00');
        $programme->capacity = 10;
        $programme->isAutoenrolled = false;
        $programme->event = $event;
        $programme->section = $this->createProgrammeSection($app->getContainer(), $event, 'transfer section');
        $programme->roles = [ParticipantRole::Ist];
        $this->getService($app, ProgrammeRepository::class)->persist($programme);

        return $programme;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createIst(App $app, Event $event): User
    {
        $userService = $this->getService($app, UserService::class);
        $istRepository = $this->getService($app, IstRepository::class);

        $user = $userService->registerEmailUser('admin-transfer-' . uniqid('', true) . '@example.com', $event);
        $participant = $userService->createParticipantSetRole($user, 'ist');

        $ist = $istRepository->get($participant->id);
        $ist->firstName = 'Admin';
        $ist->lastName = 'Transfer';
        $ist->nickname = 'AT';
        $ist->birthDate = DateTimeUtils::getDateTime('1990-01-01');
        $ist->email = $user->email;
        $ist->gender = 'man';
        $ist->country = 'CZ';
        $ist->contingent = 'detail.contingent.czechia';
        $istRepository->persist($ist);

        return $user;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function routedRequest(App $app, Event $event): ServerRequestInterface
    {
        $path = '/v2/event/' . $event->slug . '/admin/payments/transferPayment';

        return $this->createRequest($path, 'POST')
            ->withAttribute(RouteContext::ROUTE_PARSER, $app->getRouteCollector()->getRouteParser())
            ->withAttribute(
                RouteContext::ROUTING_RESULTS,
                $app->getRouteResolver()->computeRoutingResults($path, 'POST'),
            )
            ->withAttribute('event', $event);
    }
}
