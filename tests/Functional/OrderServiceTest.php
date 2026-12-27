<?php

declare(strict_types=1);

namespace Tests\Functional;

use Dibi\Event as DibiEvent;
use kissj\Application\DateTimeUtils;
use kissj\BankPayment\BankPaymentRepository;
use kissj\Event\Event;
use kissj\Mailer\Mailer;
use kissj\Order\OrderLineData;
use kissj\Order\OrderReleaseCause;
use kissj\Order\OrderService;
use kissj\Order\ParticipantOrder;
use kissj\Order\ParticipantOrderLine;
use kissj\Order\ParticipantOrderLineRepository;
use kissj\Order\ParticipantOrderRepository;
use kissj\Order\Price;
use kissj\Orm\EntityNotFoundException;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantRole;
use kissj\Participant\ParticipantService;
use kissj\Participant\Patrol\PatrolLeader;
use kissj\Participant\Patrol\PatrolParticipant;
use kissj\Participant\TechnicalTeam\TechnicalTeamLeader;
use kissj\Participant\TechnicalTeam\TechnicalTeamParticipant;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentService;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeEnrolment;
use kissj\Programme\ProgrammeEnrolmentRepository;
use kissj\Programme\ProgrammePricing;
use kissj\Programme\ProgrammeRepository;
use kissj\Telemetry\Metrics;
use LeanMapper\Connection;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Slim\App;
use Tests\AppTestCase;

class OrderServiceTest extends AppTestCase
{
    public function testPlaceMakesOnePaymentForAllLines(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');

        $order = $this->loadOrder($app, $event, $this->getService($app, OrderService::class)->place($ist, [
            $this->createLine($app, $event, $ist, 'Lezení', new Price(100, 0, 0)),
            $this->createLine($app, $event, $ist, 'Lanovka', new Price(250, 0, 0)),
        ]));

        self::assertSame('350', $order->payment->price);
        self::assertSame('Lezení, Lanovka', $order->payment->purpose);
        self::assertSame('order', $order->payment->kind->value);
        self::assertSame('waiting', $order->payment->status->value);
        self::assertSame($ist->id, $order->payment->participant->id);
        self::assertSame($ist->id, $order->participant->id);
        self::assertSame('waiting', $order->getStatus()->value);
        self::assertTrue($order->isLive());
        self::assertSame(['Lezení', 'Lanovka'], array_map(
            static fn (ParticipantOrderLine $line): string => $line->name,
            array_values($order->lines),
        ));
        self::assertCount(1, $this->getFreshParticipant($app, $ist)->getPayments());
        self::assertSame('paid', $this->getFreshParticipant($app, $ist)->getUserButNotNull()->status->value);
    }

    public function testPlaceIsDueAtTheStartOfTheEarliestProgramme(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $price = new Price(100, 0, 0);

        $order = $this->loadOrder($app, $event, $this->getService($app, OrderService::class)->place($ist, [
            $this->createLine($app, $event, $ist, 'later', $price, '+5 days'),
            $this->createLine($app, $event, $ist, 'earlier', $price, '+2 days'),
            new OrderLineData('without a programme', $price, null),
        ]));

        self::assertSame(
            DateTimeUtils::getDateTime('+2 days')->format('Y-m-d'),
            $order->payment->due->format('Y-m-d'),
        );
    }

    public function testPlaceRefusesAnOrderForNothing(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $line = $this->createLine($app, $event, $ist, 'free', new Price(0, 0, 0));

        $this->expectException(LogicException::class);
        $this->getService($app, OrderService::class)->place($ist, [$line]);
    }

    public function testLinePriceIsFrozen(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $member = $this->createPatrolMemberOnEvent($app, $event, 'first member');
        $leader = $this->getFreshParticipant($app, $member->patrolLeader);
        $programme = $this->createProgramme($app, $event, 'Lezení');
        $programme->prices = ['pl' => 200, 'pp' => 100];
        $this->getService($app, ProgrammeRepository::class)->persist($programme);
        $pricing = $this->getService($app, ProgrammePricing::class);
        $order = $this->getService($app, OrderService::class)->place($leader, [
            new OrderLineData(
                $programme->name,
                $pricing->getPrice($programme, $leader),
                $this->getService($app, ProgrammeEnrolmentRepository::class)->create($programme, $leader),
            ),
        ]);

        $programme->prices = ['pl' => 999, 'pp' => 999];
        $this->getService($app, ProgrammeRepository::class)->persist($programme);
        $secondMember = new PatrolParticipant();
        self::assertInstanceOf(PatrolLeader::class, $leader);
        $secondMember->patrolLeader = $leader;
        $this->getService($app, ParticipantRepository::class)->persist($secondMember);

        self::assertEquals(
            new Price(999, 999, 2),
            $pricing->getPrice($programme, $this->getFreshParticipant($app, $leader)),
        );
        $freshOrder = $this->loadOrder($app, $event, $order);
        self::assertEquals(new Price(200, 100, 1), array_values($freshOrder->lines)[0]->getPrice());
        self::assertSame('300', $freshOrder->payment->price);
    }

    public function testLeaderPaysForAssignedMember(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $member = $this->createPatrolMemberOnEvent($app, $event, 'assigned member');

        $order = $this->placeOrder($app, $event, $member, new Price(0, 100, 1));

        self::assertSame($member->patrolLeader->id, $order->participant->id);
        self::assertSame($member->patrolLeader->id, $order->payment->participant->id);
        self::assertSame(
            $member->id,
            array_values($order->lines)[0]->programmeEnrolment?->participant->id,
        );
    }

    public function testTechnicalTeamLeaderPaysForAssignedMember(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $leader = $this->getFreshParticipant(
            $app,
            $this->createParticipantWithRole($app->getContainer(), 'ttl', $event),
        );
        self::assertInstanceOf(TechnicalTeamLeader::class, $leader);
        $member = new TechnicalTeamParticipant();
        $member->technicalTeamLeader = $leader;
        $this->getService($app, ParticipantRepository::class)->persist($member);

        $order = $this->placeOrder($app, $event, $member, new Price(0, 50, 1));

        self::assertSame($leader->id, $order->participant->id);
        self::assertSame($leader->id, $order->payment->participant->id);
    }

    public function testReleaseCancelsWaitingPayment(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $order = $this->placeOrder($app, $event, $ist);
        $enrolment = $this->enrolmentOf($order);

        $this->getService($app, OrderService::class)->releaseAll([$enrolment]);
        $this->getService($app, ProgrammeEnrolmentRepository::class)
            ->softDelete($enrolment, DateTimeUtils::getDateTime());

        $freshOrder = $this->loadOrder($app, $event, $order);
        self::assertSame('cancelled', $freshOrder->getStatus()->value);
        self::assertSame('canceled', $freshOrder->payment->status->value);
        self::assertFalse($freshOrder->isLive());
        self::assertSame('Lezení', $this->enrolmentOf($freshOrder)->programme->name);
    }

    public function testReleaseOfPaidOrderAsksForRefund(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $order = $this->placeOrder($app, $event, $this->createPaidIstOnEvent($app, $event, 'buyer'));
        $this->getService($app, PaymentService::class)->confirmPayment($order->payment);
        $paidOrder = $this->loadOrder($app, $event, $order);
        self::assertSame('paid', $paidOrder->getStatus()->value);

        $this->getService($app, OrderService::class)->releaseAll([$this->enrolmentOf($order)]);

        $freshOrder = $this->loadOrder($app, $event, $order);
        self::assertSame('toRefund', $freshOrder->getStatus()->value);
        self::assertSame('paid', $freshOrder->payment->status->value);
        self::assertFalse($freshOrder->isLive());
    }

    public function testReleaseOfWaivedOrderCancelsIt(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->initializeMailerSettings($app, $event);
        $order = $this->placeOrder($app, $event, $this->createPaidIstOnEvent($app, $event, 'buyer'));
        $this->getService($app, ParticipantService::class)->cancelPayment($order->payment, 'reason');
        $waivedOrder = $this->loadOrder($app, $event, $order);
        self::assertSame('waived', $waivedOrder->getStatus()->value);
        self::assertTrue($waivedOrder->isLive());

        $this->getService($app, OrderService::class)->releaseAll([$this->enrolmentOf($order)]);

        $freshOrder = $this->loadOrder($app, $event, $order);
        self::assertSame('cancelled', $freshOrder->getStatus()->value);
        self::assertFalse($freshOrder->isLive());
    }

    public function testReleaseWithoutLiveOrderDoesNothing(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $orderService = $this->getService($app, OrderService::class);
        $order = $this->placeOrder($app, $event, $ist);
        $orderService->releaseAll([$this->enrolmentOf($order)]);
        $cancelledAt = $this->loadOrder($app, $event, $order)->cancelledAt;

        $orderService->releaseAll([$this->enrolmentOf($order)]);
        $orderService->releaseAll([$this->createEnrolment($app, $event, $ist, 'free')]);

        self::assertEquals($cancelledAt, $this->loadOrder($app, $event, $order)->cancelledAt);
        self::assertCount(1, $this->getFreshParticipant($app, $ist)->getPayments());
    }

    #[DataProvider('releasedOrderProvider')]
    public function testOrderReleasedMeanwhileIsNotReleasedAgain(bool $isPaid, string $expectedStatus): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->initializeMailerSettings($app, $event);
        $order = $this->placeOrder($app, $event, $this->createPaidIstOnEvent($app, $event, 'buyer'));
        if ($isPaid) {
            $this->getService($app, PaymentService::class)->confirmPayment($order->payment);
        }
        $enrolment = $this->enrolmentOf($order);
        $metrics = $this->createMock(Metrics::class);
        $metrics->expects(self::never())->method('count');
        $orderService = $this->createOrderService($app, $metrics);
        $this->releaseWhenThePaymentIsLocked($app, $enrolment);
        $queries = $this->attachQueryCounter($app);

        $emails = $this->captureEmails($app, fn () => $orderService->notifyReleased(
            $orderService->releaseAll([$enrolment]),
            OrderReleaseCause::RemovedByAdmin,
        ));

        self::assertSame([], $emails);
        $freshOrder = $this->loadOrder($app, $event, $order);
        self::assertSame($expectedStatus, $freshOrder->getStatus()->value);
        self::assertCount(1, $this->getLoggedContexts('Released order'));
        self::assertCount(1, array_filter(
            $queries->getArrayCopy(),
            static fn (string $query): bool => preg_match('/^UPDATE .?participant_order\b/', $query) === 1,
        ));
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

    public function testIsPaidForFollowsThePaymentOfTheLiveOrder(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $order = $this->placeOrder($app, $event, $ist);
        $enrolment = $this->enrolmentOf($order);

        self::assertFalse($this->isPaidFor($app, $enrolment));
        self::assertFalse($this->isPaidFor($app, $this->createEnrolment($app, $event, $ist, 'free')));

        $payment = $this->getService($app, PaymentRepository::class)->getById($order->payment->id, $event);
        $this->getService($app, PaymentService::class)->confirmPayment($payment);
        self::assertTrue($this->isPaidFor($app, $enrolment));

        $this->getService($app, OrderService::class)->releaseAll([$enrolment]);
        self::assertFalse($this->isPaidFor($app, $enrolment));
    }

    public function testOnlyOrderToRefundCanBeMarkedRefunded(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $orderService = $this->getService($app, OrderService::class);
        $order = $this->placeOrder($app, $event, $this->createPaidIstOnEvent($app, $event, 'buyer'));

        $this->assertRefusedWith('notToRefund', fn () => $orderService->markRefunded($order));
        $this->getService($app, PaymentService::class)->confirmPayment($order->payment);
        $paidOrder = $this->loadOrder($app, $event, $order);
        $this->assertRefusedWith('notToRefund', fn () => $orderService->markRefunded($paidOrder));

        $orderService->releaseAll([$this->enrolmentOf($order)]);
        $orderService->markRefunded($this->loadOrder($app, $event, $order));

        $refundedOrder = $this->loadOrder($app, $event, $order);
        self::assertSame('refunded', $refundedOrder->getStatus()->value);
        self::assertSame('paid', $refundedOrder->payment->status->value);
        $this->assertRefusedWith('notToRefund', fn () => $orderService->markRefunded($refundedOrder));
    }

    public function testTwoStaleCopiesOfAnOrderAreRefundedOnce(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $order = $this->placeOrder($app, $event, $this->createPaidIstOnEvent($app, $event, 'buyer'));
        $this->getService($app, PaymentService::class)->confirmPayment($order->payment);
        $this->getService($app, OrderService::class)->releaseAll([$this->enrolmentOf($order)]);
        $firstCopy = $this->loadOrder($app, $event, $order);
        $secondCopy = $this->loadOrder($app, $event, $order);
        $orderService = $this->createOrderService(
            $app,
            $this->expectOneCount('orders.refunded', ['event' => $event->slug]),
        );

        $orderService->markRefunded($firstCopy);
        $refundedAt = $this->loadOrder($app, $event, $order)->refundedAt;
        $this->assertRefusedWith('notToRefund', fn () => $orderService->markRefunded($secondCopy));

        self::assertNotNull($refundedAt);
        self::assertEquals($refundedAt, $this->loadOrder($app, $event, $order)->refundedAt);
    }

    public function testEachChangeIsCounted(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $attributes = ['event' => $event->slug];

        $order = $this->createOrderService($app, $this->expectOneCount('orders.placed', $attributes))->place(
            $ist,
            [$this->createLine($app, $event, $ist, 'Lezení', new Price(100, 0, 0))],
        );
        $loadedOrder = $this->loadOrder($app, $event, $order);
        $this->getService($app, PaymentService::class)->confirmPayment($loadedOrder->payment);
        $this->createOrderService($app, $this->expectOneCount('orders.released', $attributes))
            ->releaseAll([$this->enrolmentOf($loadedOrder)]);
        $this->createOrderService($app, $this->expectOneCount('orders.refunded', $attributes))
            ->markRefunded($this->loadOrder($app, $event, $order));

        $this->initializeMailerSettings($app, $event);
        $this->placeOrder($app, $event, $ist);
        $this->createOrderService($app, $this->expectOneCount('orders.expired', $attributes))
            ->expireDue($event, DateTimeUtils::getDateTime('+20 days'));
    }

    public function testPlacedEmailCarriesAmountAndSymbol(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->mutateEventForTest($app->getContainer(), $event, ['accountNumber' => '2171532/0800']);
        $this->initializeMailerSettings($app, $event);
        $leader = $this->createPatrolMemberOnEvent($app, $event, 'member')->patrolLeader;
        $emails = $this->captureEmails(
            $app,
            function () use ($app, $event, $leader): void {
                $this->placeOrder($app, $event, $leader, new Price(200, 100, 6));
            },
        );
        self::assertSame([], $emails);
        $order = $this->ordersOf($app, $event)[0];

        $emails = $this->captureEmails(
            $app,
            fn () => $this->getService($app, OrderService::class)->notifyPlaced($order),
        );

        $due = $order->payment->due->format('d. m. Y');
        self::assertCount(1, $emails);
        self::assertSame($leader->getUserButNotNull()->email, $emails[0]->getTo()[0]->getAddress());
        self::assertSame(
            $event->readableName . ' - ' . $this->translate($app, 'email.order-placed.subject', ['%date%' => $due]),
            $emails[0]->getSubject(),
        );
        self::assertCount(1, $emails[0]->getAttachments());
        $body = (string)$emails[0]->getHtmlBody();
        self::assertStringContainsString('Lezení', $body);
        self::assertStringContainsString('800 ' . $order->payment->currency, $body);
        self::assertStringContainsString('200 ' . $order->payment->currency, $body);
        self::assertStringContainsString('6 × 100 ' . $order->payment->currency, $body);
        self::assertStringContainsString($order->payment->variableSymbol, $body);
        self::assertStringContainsString('2171532/0800', $body);
        self::assertStringContainsString($due, $body);
        self::assertStringContainsString('cid:qr_payment', $body);
    }

    public function testPlacedEmailHasNoBreakdownWithoutMembers(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->initializeMailerSettings($app, $event);
        $order = $this->placeOrder($app, $event, $this->createPaidIstOnEvent($app, $event, 'buyer'));

        $emails = $this->captureEmails(
            $app,
            fn () => $this->getService($app, OrderService::class)->notifyPlaced($order),
        );

        self::assertCount(1, $emails);
        self::assertStringNotContainsString('×', (string)$emails[0]->getHtmlBody());
    }

    public function testExpiredEmailSaysWhatWasReleased(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->initializeMailerSettings($app, $event);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $order = $this->placeOrder($app, $event, $ist);

        $emails = $this->captureEmails(
            $app,
            fn () => $this->getService($app, Mailer::class)->sendOrderExpired($order),
        );

        self::assertCount(1, $emails);
        self::assertSame($ist->getUserButNotNull()->email, $emails[0]->getTo()[0]->getAddress());
        $body = (string)$emails[0]->getHtmlBody();
        self::assertStringContainsString('Lezení', $body);
        self::assertStringContainsString($this->translate($app, 'email.order-expired.dontPay'), $body);
        self::assertStringNotContainsString($order->payment->variableSymbol, $body);
    }

    public function testExpiredEmailNamesTheMemberWhoLostThePlace(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->initializeMailerSettings($app, $event);
        $member = $this->createPatrolMemberOnEvent($app, $event, 'Bobek');
        $order = $this->placeOrder($app, $event, $member);

        $emails = $this->captureEmails(
            $app,
            fn () => $this->getService($app, Mailer::class)->sendOrderExpired($order),
        );

        self::assertCount(1, $emails);
        self::assertSame(
            $member->patrolLeader->getUserButNotNull()->email,
            $emails[0]->getTo()[0]->getAddress(),
        );
        $body = (string)$emails[0]->getHtmlBody();
        self::assertStringContainsString('Uvolnili jsme místo člena Member Of Patrol - Bobek: Lezení', $body);
        self::assertStringNotContainsString('tvoje místo', $body);
    }

    public function testCancelledPaymentEmailNamesTheMemberWhoKeepsThePlace(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->initializeMailerSettings($app, $event);
        $member = $this->createPatrolMemberOnEvent($app, $event, 'Bobek');
        $order = $this->placeOrder($app, $event, $member);

        $emails = $this->captureEmails(
            $app,
            fn () => $this->getService($app, ParticipantService::class)->cancelPayment($order->payment, 'reason'),
        );

        self::assertCount(1, $emails);
        $body = (string)$emails[0]->getHtmlBody();
        self::assertStringContainsString('Místo zůstává členovi: Member Of Patrol - Bobek.', $body);
        self::assertStringNotContainsString('Tvoje místo', $body);
    }

    public function testOrderOfOtherEventIsNotFound(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $otherEvent = $this->getObrokTestEvent($app);
        $order = $this->placeOrder($app, $event, $this->createPaidIstOnEvent($app, $event, 'buyer'));
        $repository = $this->getService($app, ParticipantOrderRepository::class);

        self::assertContains($order->id, $this->idsOf($repository->findForEvent($event)));
        self::assertNotContains($order->id, $this->idsOf($repository->findForEvent($otherEvent)));

        $this->expectException(EntityNotFoundException::class);
        $repository->getById($order->id, $otherEvent);
    }

    public function testLiveOrdersAreFoundByEnrolment(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $repository = $this->getService($app, ParticipantOrderRepository::class);
        $released = $this->placeOrder($app, $event, $ist);
        $this->getService($app, OrderService::class)->releaseAll([$this->enrolmentOf($released)]);
        $first = $this->placeOrder($app, $event, $ist);
        $othersOrder = $this->placeOrder($app, $event, $this->createPaidIstOnEvent($app, $event, 'other buyer'));

        self::assertSame($first->id, $repository->findLiveForEnrolment($this->enrolmentOf($first))?->id);
        self::assertNull($repository->findLiveForEnrolment($this->enrolmentOf($released)));

        $byEnrolment = $repository->findLiveByEnrolmentIds([
            $this->enrolmentOf($released)->id,
            $this->enrolmentOf($first)->id,
            $this->enrolmentOf($othersOrder)->id,
        ]);
        self::assertSame(
            [
                $this->enrolmentOf($first)->id => $first->id,
                $this->enrolmentOf($othersOrder)->id => $othersOrder->id,
            ],
            array_map(static fn (ParticipantOrder $order): int => $order->id, $byEnrolment),
        );
        self::assertSame([], $repository->findLiveByEnrolmentIds([]));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function placeOrder(
        App $app,
        Event $event,
        Participant $participant,
        Price $price = new Price(100, 0, 0),
    ): ParticipantOrder {
        return $this->loadOrder($app, $event, $this->getService($app, OrderService::class)->place(
            $participant,
            [$this->createLine($app, $event, $participant, 'Lezení', $price)],
        ));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function loadOrder(App $app, Event $event, ParticipantOrder $order): ParticipantOrder
    {
        return $this->getService($app, ParticipantOrderRepository::class)->getById($order->id, $event);
    }

    private function enrolmentOf(ParticipantOrder $order): ProgrammeEnrolment
    {
        $enrolment = array_values($order->lines)[0]->programmeEnrolment;
        self::assertNotNull($enrolment);

        return $enrolment;
    }

    /**
     * @param list<ParticipantOrder> $orders
     * @return list<int>
     */
    private function idsOf(array $orders): array
    {
        return array_map(static fn (ParticipantOrder $order): int => $order->id, $orders);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function isPaidFor(App $app, ProgrammeEnrolment $enrolment): bool
    {
        return $this->getService($app, PaymentRepository::class)->transactional(
            fn (): bool => $this->getService($app, OrderService::class)->isPaidFor($enrolment),
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function releaseWhenThePaymentIsLocked(App $app, ProgrammeEnrolment $enrolment): void
    {
        $isReleased = false;
        $this->getService($app, Connection::class)->onEvent[] = function (DibiEvent $dibiEvent) use (
            $app,
            $enrolment,
            &$isReleased,
        ): void {
            if ($isReleased || preg_match('/^SELECT \* FROM .?payment.? WHERE id = /', $dibiEvent->sql) !== 1) {
                return;
            }

            $isReleased = true;
            self::assertCount(1, $this->getService($app, OrderService::class)->releaseAll([$enrolment]));
        };
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createOrderService(App $app, Metrics $metrics): OrderService
    {
        return new OrderService(
            $this->getService($app, ParticipantOrderRepository::class),
            $this->getService($app, ParticipantOrderLineRepository::class),
            $this->getService($app, PaymentRepository::class),
            $this->getService($app, PaymentService::class),
            $this->getService($app, BankPaymentRepository::class),
            $this->getService($app, ParticipantRepository::class),
            $this->getService($app, ProgrammeRepository::class),
            $this->getService($app, ProgrammeEnrolmentRepository::class),
            $this->getService($app, Mailer::class),
            $metrics,
            $this->getService($app, LoggerInterface::class),
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createLine(
        App $app,
        Event $event,
        Participant $participant,
        string $programmeName,
        Price $price,
        string $start = '+30 days',
    ): OrderLineData {
        return new OrderLineData(
            $programmeName,
            $price,
            $this->createEnrolment($app, $event, $participant, $programmeName, $start),
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createEnrolment(
        App $app,
        Event $event,
        Participant $participant,
        string $programmeName,
        string $start = '+30 days',
    ): ProgrammeEnrolment {
        return $this->getService($app, ProgrammeEnrolmentRepository::class)->create(
            $this->createProgramme($app, $event, $programmeName, $start),
            $participant,
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createProgramme(
        App $app,
        Event $event,
        string $name,
        string $start = '+30 days',
    ): Programme {
        $programme = new Programme();
        $programme->name = $name;
        $programme->description = 'description';
        $programme->start = DateTimeUtils::getDateTime($start);
        $programme->end = DateTimeUtils::getDateTime($start)->modify('+2 hours');
        $programme->capacity = 10;
        $programme->isAutoenrolled = false;
        $programme->event = $event;
        $programme->section = $this->createProgrammeSection($app->getContainer(), $event);
        $programme->subcamps = [];
        $programme->roles = ParticipantRole::all();
        $programme->prices = [];
        $this->getService($app, ProgrammeRepository::class)->persist($programme);

        return $programme;
    }
}
