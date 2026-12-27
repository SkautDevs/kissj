<?php

declare(strict_types=1);

namespace Tests\Postgres;

use Closure;
use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Order\ParticipantOrder;
use kissj\Order\ParticipantOrderRepository;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantRole;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentService;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeEnrolmentService;
use kissj\Programme\ProgrammeRepository;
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
