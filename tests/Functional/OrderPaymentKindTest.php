<?php

declare(strict_types=1);

namespace Tests\Functional;

use DateTimeImmutable;
use kissj\Application\DateTimeUtils;
use kissj\BankPayment\BankPayment;
use kissj\BankPayment\BankPaymentRepository;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Order\ParticipantOrderRepository;
use kissj\Participant\Admin\PaymentTransferService;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantService;
use kissj\Participant\Troop\TroopParticipant;
use kissj\Participant\Troop\TroopService;
use kissj\Payment\FinancesStatisticsService;
use kissj\Payment\Payment;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentService;
use kissj\Payment\PaymentSource;
use kissj\Payment\PaymentStatus;
use kissj\User\UserStatus;
use Monolog\Level;
use Psr\Container\ContainerInterface;
use Slim\App;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\AppTestCase;

class OrderPaymentKindTest extends AppTestCase
{
    public function testOrderPaymentCarriesItsOwnData(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $registrationPayment = $this->createRegistrationPayment($app, $event, $participant, PaymentStatus::Paid);

        $registrationNote = $this->getService($app, PaymentService::class)
            ->createAndPersistNewEventPayment($participant)->note;

        $orderPayment = $this->loadPayment($app, $event, $this->createOrderPayment($app, $participant));

        self::assertSame('order', $orderPayment->kind->value);
        self::assertTrue($orderPayment->isForOrder());
        self::assertSame('waiting', $orderPayment->status->value);
        self::assertSame('250', $orderPayment->price);
        self::assertSame('Climbing', $orderPayment->purpose);
        self::assertSame(
            DateTimeUtils::getDateTime('+3 days')->format('Y-m-d'),
            $orderPayment->due->format('Y-m-d'),
        );
        self::assertNotSame($registrationPayment->variableSymbol, $orderPayment->variableSymbol);
        self::assertSame($registrationNote, $orderPayment->note);
        $freshRegistrationPayment = $this->loadPayment($app, $event, $registrationPayment);
        self::assertSame('registration', $freshRegistrationPayment->kind->value);
        self::assertFalse($freshRegistrationPayment->isForOrder());
    }

    public function testConfirmingOrderPaymentKeepsRegistrationUntouched(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $participant->registrationPayDate = DateTimeUtils::getDateTime('2020-05-06 12:00:00');
        $this->getService($app, ParticipantRepository::class)->persist($participant);
        $payDate = $this->getFreshParticipant($app, $participant)->registrationPayDate;
        $this->createRegistrationPayment($app, $event, $participant, PaymentStatus::Paid);
        $orderPayment = $this->createOrderPayment($app, $participant);

        $emails = $this->captureEmails($app, function () use ($app, $event, $orderPayment): void {
            $result = $this->getService($app, PaymentService::class)
                ->confirmPayment($this->loadPayment($app, $event, $orderPayment));

            self::assertCount(1, $result->messages);
            self::assertSame('flash.success.confirmOrderPayment', $result->messages[0]->translationKey);
        });

        self::assertCount(0, $emails);
        self::assertSame('paid', $this->freshPaymentStatus($app, $event, $orderPayment));
        self::assertNotNull($this->loadPayment($app, $event, $orderPayment)->paidAt);
        self::assertSame('paid', $this->freshUserStatus($app, $participant));
        self::assertEquals($payDate, $this->getFreshParticipant($app, $participant)->registrationPayDate);
    }

    public function testConfirmingRegistrationPaymentIgnoresWaitingOrderPayment(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $registrationPayment = $this->createRegistrationPayment($app, $event, $participant, PaymentStatus::Waiting);
        $orderPayment = $this->createOrderPayment($app, $participant);

        $this->getService($app, PaymentService::class)
            ->confirmPayment($this->loadPayment($app, $event, $registrationPayment));

        self::assertSame('paid', $this->freshUserStatus($app, $participant));
        self::assertSame('waiting', $this->freshPaymentStatus($app, $event, $orderPayment));
    }

    public function testCancellingOrderPaymentKeepsStatusAndSendsReason(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $this->createRegistrationPayment($app, $event, $participant, PaymentStatus::Paid);
        $orderPayment = $this->createOrderPayment($app, $participant);

        $emails = $this->captureEmails(
            $app,
            fn () => $this->getService($app, ParticipantService::class)
                ->cancelPayment($this->loadPayment($app, $event, $orderPayment), 'the rope broke'),
        );

        self::assertSame('canceled', $this->freshPaymentStatus($app, $event, $orderPayment));
        self::assertSame('paid', $this->freshUserStatus($app, $participant));
        self::assertNull($this->getFreshParticipant($app, $participant)->registrationPayDate);
        self::assertCount(1, $emails);
        self::assertSame($participant->getUserButNotNull()->email, $emails[0]->getTo()[0]->getAddress());
        self::assertSame(
            $event->readableName . ' - ' . $this->translate($app, 'email.order-payment-cancelled.subject'),
            $emails[0]->getSubject(),
        );
        $body = (string)$emails[0]->getHtmlBody();
        self::assertStringContainsString('Climbing', $body);
        self::assertStringContainsString('the rope broke', $body);
        self::assertStringContainsString('Tuto platbu už neplať!', $body);
        self::assertStringContainsString('Tvoje místo ti zůstává.', $body);
    }

    public function testFailedEmailDoesNotStopTheCancelOfAnOrderPayment(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $orderPayment = $this->createOrderPayment($app, $participant);
        $this->failSending($app, new TransportException('mail server is down'));
        $this->expectLog(Level::Error, 'Failed to send an email');

        $this->getService($app, ParticipantService::class)
            ->cancelPayment($this->loadPayment($app, $event, $orderPayment), 'reason');

        self::assertSame('canceled', $this->freshPaymentStatus($app, $event, $orderPayment));
        self::assertSame(
            ['order-payment-cancelled'],
            array_column($this->getLoggedContexts('Failed to send an email'), 'templateName'),
        );
    }

    public function testCancellingOrderPaymentOfPersonWithoutRegistrationPaymentKeepsStatus(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $orderPayment = $this->createOrderPayment($app, $participant);

        $this->getService($app, ParticipantService::class)
            ->cancelPayment($this->loadPayment($app, $event, $orderPayment), 'reason');

        self::assertSame('paid', $this->freshUserStatus($app, $participant));
    }

    public function testCancelWaitingPaymentReportsPaymentPaidBehindTheEntity(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $paymentService = $this->getService($app, PaymentService::class);
        $paidOrderPayment = $this->createOrderPayment($app, $participant);
        $staleOrderPayment = $this->loadPayment($app, $event, $paidOrderPayment);
        $waitingOrderPayment = $this->createOrderPayment($app, $participant);
        $paymentService->confirmPayment($paidOrderPayment);

        self::assertFalse($paymentService->cancelWaitingPayment($staleOrderPayment, PaymentSource::OrderExpired));
        self::assertTrue($paymentService->cancelWaitingPayment($waitingOrderPayment, PaymentSource::OrderReleased));

        self::assertSame('paid', $this->freshPaymentStatus($app, $event, $paidOrderPayment));
        self::assertSame('canceled', $this->freshPaymentStatus($app, $event, $waitingOrderPayment));
    }

    public function testPriceOfOrderPaymentCannotBeChanged(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $this->createRegistrationPayment($app, $event, $participant, PaymentStatus::Paid);
        $orderPayment = $this->loadPayment($app, $event, $this->createOrderPayment($app, $participant));

        $this->assertRefusedWith(
            'orderPriceFixed',
            fn () => $this->getService($app, ParticipantService::class)
                ->changePaymentPrice($orderPayment, 100, 'reason'),
        );

        self::assertSame('waiting', $this->freshPaymentStatus($app, $event, $orderPayment));
        self::assertCount(2, $this->getFreshParticipant($app, $participant)->getPayments());
    }

    public function testDuePaymentsButtonSkipsOrderPayments(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $this->createRegistrationPayment($app, $event, $participant, PaymentStatus::Paid);
        $orderPayment = $this->createOrderPayment($app, $participant, DateTimeUtils::getDateTime('-5 days'));
        $freeParticipant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $onlyPayment = $this->createOrderPayment($app, $freeParticipant, DateTimeUtils::getDateTime('-5 days'));

        $this->getService($app, PaymentService::class)->cancelDuePayments($event);

        self::assertSame('waiting', $this->freshPaymentStatus($app, $event, $orderPayment));
        self::assertSame('paid', $this->freshUserStatus($app, $participant));
        self::assertSame('waiting', $this->freshPaymentStatus($app, $event, $onlyPayment));
        self::assertSame('paid', $this->freshUserStatus($app, $freeParticipant));
    }

    public function testDueRegistrationPaymentIsCancelledBesideOrderPayment(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $registrationPayment = $this->createRegistrationPayment($app, $event, $participant, PaymentStatus::Waiting);
        $registrationPayment->due = DateTimeUtils::getDateTime('-5 days');
        $this->getService($app, PaymentRepository::class)->persist($registrationPayment);
        $orderPayment = $this->createOrderPayment($app, $participant);

        $this->getService($app, PaymentService::class)->cancelDuePayments($event);

        self::assertSame('canceled', $this->freshPaymentStatus($app, $event, $registrationPayment));
        self::assertSame('open', $this->freshUserStatus($app, $participant));
        self::assertSame('waiting', $this->freshPaymentStatus($app, $event, $orderPayment));
    }

    public function testTransferMovesOnlyRegistrationPayment(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $paymentService = $this->getService($app, PaymentService::class);
        $from = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $paidOrderPayment = $this->createOrderPayment($app, $from);
        $paymentService->confirmPayment($paidOrderPayment);
        $registrationPayment = $this->createRegistrationPayment($app, $event, $from, PaymentStatus::Paid);
        $to = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $waitingRegistrationPayment = $this->createRegistrationPayment($app, $event, $to, PaymentStatus::Waiting);
        $waitingOrderPayment = $this->createOrderPayment($app, $to);

        $this->getService($app, PaymentTransferService::class)->transferPayment(
            $this->getFreshParticipant($app, $from),
            $this->getFreshParticipant($app, $to),
        );

        self::assertSame([$paidOrderPayment->id], $this->paymentIdsOf($app, $from));
        self::assertSame(
            [$registrationPayment->id, $waitingRegistrationPayment->id, $waitingOrderPayment->id],
            $this->paymentIdsOf($app, $to),
        );
        self::assertSame('canceled', $this->freshPaymentStatus($app, $event, $waitingRegistrationPayment));
        self::assertSame('waiting', $this->freshPaymentStatus($app, $event, $waitingOrderPayment));
        self::assertSame('paid', $this->freshUserStatus($app, $to));
    }

    public function testTransferIsRefusedWhenOnlyAnOrderIsPaid(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $from = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $this->getService($app, PaymentService::class)->confirmPayment($this->createOrderPayment($app, $from));
        $to = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);

        self::assertSame(
            ['senderHasNoPayment'],
            $this->getService($app, PaymentTransferService::class)->checkPaymentTransfer(
                $this->getFreshParticipant($app, $from),
                $this->getFreshParticipant($app, $to),
            )->refusalCodes(),
        );
    }

    public function testTroopSwapLeavesOrderPaymentsWithTheirPerson(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTroopEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Paid);
        $promoted = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Paid);
        $this->tieToTroop($app, $promoted, $leader);
        $registrationPayment = $this->createRegistrationPayment($app, $event, $leader, PaymentStatus::Paid);
        $leaderOrderPayment = $this->createOrderPayment($app, $leader);
        $promotedOrderPayment = $this->createOrderPayment($app, $promoted);
        $troopParticipant = $this->getFreshParticipant($app, $promoted);
        self::assertInstanceOf(TroopParticipant::class, $troopParticipant);

        $this->getService($app, TroopService::class)->swapTroopLeaderWithParticipant($troopParticipant);

        self::assertSame([$leaderOrderPayment->id], $this->paymentIdsOf($app, $leader));
        self::assertSame(
            [$registrationPayment->id, $promotedOrderPayment->id],
            $this->paymentIdsOf($app, $promoted),
        );
    }

    public function testReturnToApprovalIgnoresOrderPayments(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $this->getService($app, PaymentService::class)
            ->confirmPayment($this->createOrderPayment($app, $participant));
        $this->createOrderPayment($app, $participant);
        $freshParticipant = $this->getFreshParticipant($app, $participant);

        self::assertTrue($freshParticipant->canReturnToApproval());
        $this->getService($app, ParticipantService::class)->returnToApproval($freshParticipant, 'reason');

        self::assertSame('closed', $this->freshUserStatus($app, $participant));
    }

    public function testFinancesReportSkipsOrderPayments(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $finances = $this->getService($app, FinancesStatisticsService::class);
        $before = $finances->createFinancesReport($event);
        self::assertSame([], $before->paidTotal);

        $this->createRegistrationPayment($app, $event, $participant, PaymentStatus::Paid);
        $this->createOrderPayment($app, $participant);
        $this->getService($app, PaymentService::class)
            ->confirmPayment($this->createOrderPayment($app, $participant));

        $after = $finances->createFinancesReport($event);
        self::assertSame($before->paidCount + 1, $after->paidCount);
        self::assertSame($before->waitingCount, $after->waitingCount);
        self::assertSame(['CZK' => 450.0], $after->paidTotal);
        self::assertSame($before->waitingTotal, $after->waitingTotal);
    }

    public function testReceiptSkipsOrderPayments(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $registrationPayment = $this->createRegistrationPayment($app, $event, $participant, PaymentStatus::Paid);
        $this->getService($app, PaymentService::class)
            ->confirmPayment($this->createOrderPayment($app, $participant));

        self::assertSame(
            [$registrationPayment->id],
            array_map(
                static fn (Payment $payment): int => $payment->id,
                $this->getFreshParticipant($app, $participant)->getPaidPaymentsWithNonZeroPrice(),
            ),
        );
    }

    public function testWsjPriceLadderIgnoresOrderPayments(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTypedTestEvent($app, 'wsj', 'wsj-order-payments');
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Paid);
        $this->createRegistrationPayment($app, $event, $leader, PaymentStatus::Paid);
        $this->createOrderPayment($app, $leader);

        self::assertSame(15_000, $event->eventType->getPrice($this->getFreshParticipant($app, $leader)));
        self::assertSame(
            [$leader->id],
            array_values(array_map(
                static fn (Participant $participant): int => $participant->id,
                $this->getService($app, ParticipantRepository::class)
                    ->getPaidParticipantsWithExactPayments($event, 1, 10),
            )),
        );
    }

    public function testBankTransferPairsOrderPayment(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $orderPayment = $this->createOrderPayment($app, $participant);
        $bankPaymentRepository = $this->getService($app, BankPaymentRepository::class);
        $bankPayment = $this->createBankPayment($bankPaymentRepository, $event);
        $bankPayment->variableSymbol = $orderPayment->variableSymbol;
        $bankPayment->price = $orderPayment->price;
        $bankPayment->currency = 'CZK';
        $bankPaymentRepository->persist($bankPayment);

        $this->getService($app, PaymentService::class)->updatePayments($event);

        self::assertSame('paid', $this->freshPaymentStatus($app, $event, $orderPayment));
        self::assertSame(
            BankPayment::STATUS_PAIRED,
            $bankPaymentRepository->getById($bankPayment->id, $event)->status,
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function prepareEvent(App $app): Event
    {
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $this->initializeMailerSettings($app, $event);

        return $event;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createRegistrationPayment(
        App $app,
        Event $event,
        Participant $participant,
        PaymentStatus $status,
    ): Payment {
        return $this->createFinancesPayment($app, $event, $status, '450', participant: $participant);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createOrderPayment(App $app, Participant $payer, ?DateTimeImmutable $due = null): Payment
    {
        $payment = $this->getService($app, PaymentService::class)->createAndPersistNewOrderPayment(
            $payer,
            250,
            'Climbing',
            $due ?? DateTimeUtils::getDateTime('+3 days'),
        );
        $this->getService($app, ParticipantOrderRepository::class)->create($payer, $payment);

        return $payment;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function loadPayment(App $app, Event $event, Payment $payment): Payment
    {
        return $this->getService($app, PaymentRepository::class)->getById($payment->id, $event);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function freshPaymentStatus(App $app, Event $event, Payment $payment): string
    {
        return $this->loadPayment($app, $event, $payment)->status->value;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function freshUserStatus(App $app, Participant $participant): string
    {
        return $this->getFreshParticipant($app, $participant)->getUserButNotNull()->status->value;
    }

    /**
     * @param App<ContainerInterface> $app
     * @return list<int>
     */
    private function paymentIdsOf(App $app, Participant $participant): array
    {
        $ids = array_map(
            static fn (Payment $payment): int => $payment->id,
            array_values($this->getFreshParticipant($app, $participant)->getPayments()),
        );
        sort($ids);

        return $ids;
    }
}
