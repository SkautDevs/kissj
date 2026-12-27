<?php

declare(strict_types=1);

namespace Tests\Postgres;

use Closure;
use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Order\ParticipantOrder;
use kissj\Order\ParticipantOrderLine;
use kissj\Order\ParticipantOrderRepository;
use kissj\Participant\Admin\PaymentTransferService;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantRole;
use kissj\Participant\ParticipantService;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentService;
use kissj\Payment\PaymentStatus;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeEnrolmentService;
use kissj\Programme\ProgrammeRepository;
use kissj\User\UserStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Slim\App;

class PaidEnrolmentRaceTest extends RaceTestCase
{
    private const string EVENT_SLUG = 'test-event-slug';

    public function testWithdrawBeforeTheConfirmationCancelsThePayment(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programmeId = $this->createProgrammeId($app, $event);
        $istId = $this->createPaidIstOnEvent($app, $event, 'buyer')->id;
        $paymentId = $this->enrol($app, $istId, $programmeId)->payment->id;

        $outcomes = $this->raceBehindRowLock(
            $app,
            'payment',
            $paymentId,
            $this->withdraw($istId, $programmeId),
            $this->confirmPayment($paymentId),
        );

        self::assertTrue($outcomes[0]->isSuccess());
        self::assertSame('notWaiting', $outcomes[1]->refusal);
        $order = $this->getOrder($app);
        self::assertSame('cancelled', $order->getStatus()->value);
        self::assertSame('canceled', $order->payment->status->value);
        self::assertSame([], $this->enrolledProgrammeIds($app, $istId));
    }

    public function testConfirmationBeforeTheWithdrawLocksTheEnrolment(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programmeId = $this->createProgrammeId($app, $event);
        $istId = $this->createPaidIstOnEvent($app, $event, 'buyer')->id;
        $paymentId = $this->enrol($app, $istId, $programmeId)->payment->id;

        $outcomes = $this->raceBehindRowLock(
            $app,
            'payment',
            $paymentId,
            $this->confirmPayment($paymentId),
            $this->withdraw($istId, $programmeId),
        );

        self::assertTrue($outcomes[0]->isSuccess());
        self::assertSame('paidLocked', $outcomes[1]->refusal);
        $order = $this->getOrder($app);
        self::assertSame('paid', $order->getStatus()->value);
        self::assertTrue($order->isLive());
        self::assertSame([$programmeId], $this->enrolledProgrammeIds($app, $istId));
    }

    public function testTransferBeforeTheConfirmationCancelsThePayment(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programmeId = $this->createProgrammeId($app, $event);
        $giverId = $this->createGiverId($app, $event);
        $recipientId = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved)->id;
        $paymentId = $this->enrol($app, $giverId, $programmeId)->payment->id;

        $outcomes = $this->raceBehindRowLock(
            $app,
            'payment',
            $paymentId,
            $this->transferTicket($giverId, $recipientId),
            $this->confirmPayment($paymentId),
        );

        self::assertTrue($outcomes[0]->isSuccess());
        self::assertSame('notWaiting', $outcomes[1]->refusal);
        $order = $this->getOrder($app);
        self::assertSame('cancelled', $order->getStatus()->value);
        self::assertSame('canceled', $order->payment->status->value);
        self::assertSame($giverId, $order->participant->id);
        self::assertSame([], $this->enrolledProgrammeIds($app, $giverId));
        self::assertSame([], $this->enrolledProgrammeIds($app, $recipientId));
    }

    public function testConfirmationBeforeTheTransferMovesThePaidProgramme(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programmeId = $this->createProgrammeId($app, $event);
        $giverId = $this->createGiverId($app, $event);
        $recipientId = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved)->id;
        $paymentId = $this->enrol($app, $giverId, $programmeId)->payment->id;

        $outcomes = $this->raceBehindRowLock(
            $app,
            'payment',
            $paymentId,
            $this->confirmPayment($paymentId),
            $this->transferTicket($giverId, $recipientId),
        );

        self::assertTrue($outcomes[0]->isSuccess());
        self::assertTrue($outcomes[1]->isSuccess());
        $order = $this->getOrder($app);
        self::assertSame('paid', $order->getStatus()->value);
        self::assertTrue($order->isLive());
        self::assertSame($recipientId, $order->participant->id);
        self::assertSame($recipientId, $order->payment->participant->id);
        self::assertSame(
            [$recipientId],
            array_map(
                static fn (ParticipantOrderLine $line): ?int => $line->programmeEnrolment?->participant->id,
                $order->lines,
            ),
        );
        self::assertSame([], $this->enrolledProgrammeIds($app, $giverId));
        self::assertSame([$programmeId], $this->enrolledProgrammeIds($app, $recipientId));
    }

    #[DataProvider('releasedOrderProvider')]
    public function testCancelledRegistrationAndAdminRemovalReleaseTheOrderOnce(bool $isPaid, string $status): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programmeId = $this->createProgrammeId($app, $event);
        $istId = $this->createPaidIstOnEvent($app, $event, 'buyer')->id;
        $paymentId = $this->enrol($app, $istId, $programmeId)->payment->id;
        if ($isPaid) {
            $this->confirmPayment($paymentId)($app);
        }

        $outcomes = $this->raceBehindRowLock(
            $app,
            'payment',
            $paymentId,
            $this->cancelRegistration($istId),
            $this->removeByAdmin($istId, $programmeId),
        );

        self::assertSame(
            ['1', '0'],
            array_map(static fn (WorkerOutcome $outcome): ?string => $outcome->value, $outcomes),
        );
        self::assertSame($status, $this->getOrder($app)->getStatus()->value);
        self::assertSame([], $this->enrolledProgrammeIds($app, $istId));
    }

    /**
     * @return array<string, array{bool, string}>
     */
    public static function releasedOrderProvider(): array
    {
        return [
            'waiting order' => [false, 'cancelled'],
            'paid order' => [true, 'toRefund'],
        ];
    }

    public function testPaidOrdersAreCountedByProgramme(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programmeId = $this->createProgrammeId($app, $event);
        $paymentId = $this->enrol($app, $this->createGiverId($app, $event), $programmeId)->payment->id;
        $repository = $this->getService($app, ParticipantOrderRepository::class);
        self::assertSame([], $repository->countPaidByProgramme($event));

        $this->confirmPayment($paymentId)($app);

        self::assertSame([$programmeId => 1], $repository->countPaidByProgramme($event));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createGiverId(App $app, Event $event): int
    {
        $giver = $this->createPaidIstOnEvent($app, $event, 'giver');
        $this->createFinancesPayment($app, $event, PaymentStatus::Paid, '500', participant: $giver);

        return $giver->id;
    }

    /**
     * @return Closure(App<ContainerInterface>): null
     */
    private function transferTicket(int $giverId, int $recipientId): Closure
    {
        return function (App $app) use ($giverId, $recipientId): null {
            $this->initializeMailerSettings($app, $this->event($app));
            $participantRepository = $this->getService($app, ParticipantRepository::class);
            $this->getService($app, PaymentTransferService::class)->transferPayment(
                $participantRepository->getOneBy(['id' => $giverId]),
                $participantRepository->getOneBy(['id' => $recipientId]),
            );

            return null;
        };
    }

    /**
     * @return Closure(App<ContainerInterface>): string number of sent emails
     */
    private function cancelRegistration(int $participantId): Closure
    {
        return function (App $app) use ($participantId): string {
            $this->initializeMailerSettings($app, $this->event($app));

            return (string)count($this->captureEmails(
                $app,
                fn () => $this->getService($app, ParticipantService::class)->cancelParticipant(
                    $this->getService($app, ParticipantRepository::class)->getOneBy(['id' => $participantId]),
                ),
            ));
        };
    }

    /**
     * @return Closure(App<ContainerInterface>): string number of sent emails
     */
    private function removeByAdmin(int $participantId, int $programmeId): Closure
    {
        return function (App $app) use ($participantId, $programmeId): string {
            $event = $this->event($app);
            $this->initializeMailerSettings($app, $event);

            return (string)count($this->captureEmails(
                $app,
                fn () => $this->getService($app, ProgrammeEnrolmentService::class)->adminRemove(
                    $this->getService($app, ProgrammeRepository::class)->getActiveById($programmeId, $event),
                    $this->getService($app, ParticipantRepository::class)->getOneBy(['id' => $participantId]),
                ),
            ));
        };
    }

    /**
     * @return Closure(App<ContainerInterface>): null
     */
    private function withdraw(int $participantId, int $programmeId): Closure
    {
        return function (App $app) use ($participantId, $programmeId): null {
            $this->getService($app, ProgrammeEnrolmentService::class)->withdraw(
                $this->getService($app, ParticipantRepository::class)->getOneBy(['id' => $participantId]),
                $programmeId,
            );

            return null;
        };
    }

    /**
     * @return Closure(App<ContainerInterface>): null
     */
    private function confirmPayment(int $paymentId): Closure
    {
        return function (App $app) use ($paymentId): null {
            $this->getService($app, PaymentService::class)->confirmPayment(
                $this->getService($app, PaymentRepository::class)->getById($paymentId, $this->event($app)),
            );

            return null;
        };
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function enrol(App $app, int $participantId, int $programmeId): ParticipantOrder
    {
        $this->getService($app, ProgrammeEnrolmentService::class)->enrol(
            $this->getService($app, ParticipantRepository::class)->getOneBy(['id' => $participantId]),
            $programmeId,
            150,
        );

        return $this->getOrder($app);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function getOrder(App $app): ParticipantOrder
    {
        $orders = $this->getService($app, ParticipantOrderRepository::class)->findForEvent($this->event($app));
        self::assertCount(1, $orders);

        return $orders[0];
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function prepareEvent(App $app): Event
    {
        $this->setEventType($app->getContainer(), 'navigamus', self::EVENT_SLUG);
        $this->openProgrammeEnrolmentWindow($app, self::EVENT_SLUG);
        $event = $this->event($app);
        $this->initializeMailerSettings($app, $event);

        return $event;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function event(App $app): Event
    {
        return $this->getService($app, EventRepository::class)->getOneBy(['slug' => self::EVENT_SLUG]);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createProgrammeId(App $app, Event $event): int
    {
        $programme = new Programme();
        $programme->event = $event;
        $programme->section = $this->createProgrammeSection($app->getContainer(), $event);
        $programme->name = 'race';
        $programme->description = 'description';
        $programme->start = DateTimeUtils::getDateTime('2099-06-05 08:00');
        $programme->end = DateTimeUtils::getDateTime('2099-06-05 10:00');
        $programme->capacity = 5;
        $programme->isAutoenrolled = false;
        $programme->subcamps = [];
        $programme->roles = [ParticipantRole::Ist];
        $programme->prices = ['ist' => 150];
        $this->getService($app, ProgrammeRepository::class)->persist($programme);

        return $programme->id;
    }

    /**
     * @param App<ContainerInterface> $app
     * @return list<int>
     */
    private function enrolledProgrammeIds(App $app, int $participantId): array
    {
        return array_map(
            static fn (Programme $programme): int => $programme->id,
            $this->getService($app, ProgrammeRepository::class)->findActiveForParticipant(
                $this->getService($app, ParticipantRepository::class)->getOneBy(['id' => $participantId]),
            ),
        );
    }
}
