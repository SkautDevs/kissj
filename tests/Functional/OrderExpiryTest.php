<?php

declare(strict_types=1);

namespace Tests\Functional;

use DateTimeImmutable;
use Dibi\Event as DibiEvent;
use kissj\Application\DateTimeUtils;
use kissj\BankPayment\BankPayment;
use kissj\BankPayment\BankPaymentRepository;
use kissj\Command\UpdatePaymentsCommand;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Event\EventScope;
use kissj\FlashMessages\MessageSeverity;
use kissj\Order\OrderLineData;
use kissj\Order\OrderService;
use kissj\Order\ParticipantOrder;
use kissj\Order\ParticipantOrderLine;
use kissj\Order\Price;
use kissj\Order\ParticipantOrderRepository;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRole;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentResult;
use kissj\Payment\PaymentResultMessage;
use kissj\Payment\PaymentService;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeEnrolment;
use kissj\Programme\ProgrammeEnrolmentRepository;
use kissj\Programme\ProgrammeEnrolmentService;
use kissj\Programme\ProgrammeRepository;
use kissj\Translation\CurrentTranslator;
use LeanMapper\Connection;
use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Slim\App;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Tests\AppTestCase;
use Throwable;

class OrderExpiryTest extends AppTestCase
{
    private const string NOW = '2030-05-11 09:00:00';
    private const string TWO_DAYS_AGO = '2030-05-09 15:00:00';

    public function testOrderDueTwoDaysAgoExpiresAndFreesThePlace(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $order = $this->placeOrderDue($app, $event, $ist, self::TWO_DAYS_AGO);
        $programme = $this->enrolmentOf($order)->programme;
        self::assertSame(1, $this->countTaken($app, $programme));

        $expiredCount = null;
        $emails = $this->captureEmails($app, function () use ($app, $event, &$expiredCount): void {
            $expiredCount = $this->expireDue($app, $event);
        });

        self::assertSame(1, $expiredCount);
        $expired = $this->ordersOf($app, $event)[0];
        self::assertSame('expired', $expired->getStatus()->value);
        self::assertNull($expired->cancelledAt);
        self::assertSame('canceled', $expired->payment->status->value);
        self::assertSame(0, $this->countTaken($app, $programme));
        self::assertNotNull($this->enrolmentOf($expired)->deletedAt);
        self::assertSame($programme->id, $this->enrolmentOf($expired)->programme->id);
        self::assertSame('paid', $this->getFreshParticipant($app, $ist)->getUserButNotNull()->status->value);
        self::assertSame([$ist->getUserButNotNull()->email], $this->recipientsOf($emails));
        self::assertStringContainsString('Objednávka zrušena, nepřišla platba', (string)$emails[0]->getSubject());

        self::assertSame([], $this->captureEmails($app, fn () => self::assertSame(0, $this->expireDue($app, $event))));
    }

    #[DataProvider('dueProvider')]
    public function testOrderExpiresOnceTheDayAfterItsDueDayIsOver(
        string $due,
        string $now,
        string $expectedStatus,
    ): void {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $this->placeOrderDue($app, $event, $this->createPaidIstOnEvent($app, $event, 'buyer'), $due);

        $this->expireDue($app, $event, DateTimeUtils::getDateTime($now));

        self::assertSame([$expectedStatus], $this->orderStatuses($app, $event));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function dueProvider(): array
    {
        return [
            'end of the day before yesterday' => ['2030-05-09 23:59:59', '2030-05-11T00:00:00+02:00', 'expired'],
            'start of yesterday' => ['2030-05-10 00:00:00', '2030-05-11T23:59:59+02:00', 'waiting'],
            'end of yesterday' => ['2030-05-10 23:59:59', '2030-05-11T09:00:00+02:00', 'waiting'],
            'earlier today' => ['2030-05-11 08:00:00', '2030-05-11T09:00:00+02:00', 'waiting'],
            'tomorrow' => ['2030-05-12 08:00:00', '2030-05-11T09:00:00+02:00', 'waiting'],
            'two days ago here, yesterday in utc' => ['2030-05-09 23:00:00', '2030-05-10T22:30:00+00:00', 'expired'],
        ];
    }

    public function testOverdueOrderOfAStartedProgrammeWaitsForTheAdmin(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $started = $this->placeOrderDue($app, $event, $ist, self::TWO_DAYS_AGO, self::NOW);
        $this->placeOrderDue($app, $event, $ist, self::TWO_DAYS_AGO, '2030-05-11 09:01:00');

        $emails = $this->captureEmails($app, fn () => self::assertSame(1, $this->expireDue($app, $event)));

        self::assertCount(1, $emails);
        self::assertSame(['expired', 'waiting'], $this->orderStatuses($app, $event));
        self::assertSame('waiting', $this->ordersOf($app, $event)[1]->payment->status->value);
        self::assertSame(1, $this->countTaken($app, $this->enrolmentOf($started)->programme));
    }

    public function testSettledOrdersStay(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $this->placeOrderDue($app, $event, $ist, self::TWO_DAYS_AGO);
        $this->payNewestOrder($app, $event);
        $waived = $this->placeOrderDue($app, $event, $ist, self::TWO_DAYS_AGO);
        $this->getService($app, PaymentService::class)->cancelPayment($waived->payment);
        $cancelled = $this->placeOrderDue($app, $event, $ist, self::TWO_DAYS_AGO);
        $this->getService($app, ProgrammeEnrolmentService::class)
            ->adminRemove($this->enrolmentOf($cancelled)->programme, $ist);

        $emails = $this->captureEmails($app, fn () => self::assertSame(0, $this->expireDue($app, $event)));

        self::assertSame([], $emails);
        self::assertSame(['cancelled', 'waived', 'paid'], $this->orderStatuses($app, $event));
        self::assertCount(
            2,
            $this->getService($app, ProgrammeEnrolmentRepository::class)->findActiveForParticipant($ist),
        );
    }

    public function testOrderOfOtherEventStays(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $this->placeOrderDue($app, $event, $this->createPaidIstOnEvent($app, $event, 'buyer'), self::TWO_DAYS_AGO);

        self::assertSame(0, $this->expireDue($app, $this->getObrokTestEvent($app)));
        self::assertSame(['waiting'], $this->orderStatuses($app, $event));
    }

    public function testUnresolvedBankPaymentKeepsTheOrder(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $order = $this->placeOrderDue($app, $event, $ist, self::TWO_DAYS_AGO);
        $bankPayment = $this->createBankPaymentFor($app, $event, $order, BankPayment::STATUS_FRESH);

        self::assertSame(0, $this->expireDue($app, $event));
        self::assertSame(['waiting'], $this->orderStatuses($app, $event));

        $bankPayment->status = BankPayment::STATUS_UNKNOWN;
        $this->getService($app, BankPaymentRepository::class)->persist($bankPayment);

        $emails = $this->captureEmails($app, fn () => self::assertSame(0, $this->expireDue($app, $event)));

        self::assertSame([], $emails);
        self::assertSame(['waiting'], $this->orderStatuses($app, $event));
        self::assertSame(1, $this->countTaken($app, $this->enrolmentOf($order)->programme));

        $this->getService($app, PaymentService::class)->setBankPaymentUnrelated($bankPayment->id, $event);

        self::assertSame(1, $this->expireDue($app, $event));
        self::assertSame(['expired'], $this->orderStatuses($app, $event));
    }

    #[DataProvider('resolvedBankPaymentProvider')]
    public function testResolvedBankPaymentDoesNotKeepTheOrder(string $bankPaymentStatus): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $order = $this->placeOrderDue($app, $event, $ist, self::TWO_DAYS_AGO);
        $this->createBankPaymentFor($app, $event, $order, $bankPaymentStatus);

        self::assertSame(1, $this->expireDue($app, $event));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function resolvedBankPaymentProvider(): array
    {
        return [
            'paired' => ['paired'],
            'unrelated' => ['unrelated'],
            'returned' => ['returned'],
        ];
    }

    public function testBankPaymentOfOtherEventDoesNotKeepTheOrder(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $order = $this->placeOrderDue($app, $event, $ist, self::TWO_DAYS_AGO);
        $this->createBankPaymentFor($app, $this->getObrokTestEvent($app), $order, BankPayment::STATUS_FRESH);

        self::assertSame(1, $this->expireDue($app, $event));
    }

    public function testBankPaymentDownloadedWhileTheLocksAreTakenKeepsTheOrder(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $order = $this->placeOrderDue($app, $event, $ist, self::TWO_DAYS_AGO);
        $isDownloaded = false;
        $this->getService($app, Connection::class)->onEvent[] = function (DibiEvent $dibiEvent) use (
            $app,
            $event,
            $order,
            &$isDownloaded,
        ): void {
            if (
                $isDownloaded === false
                && preg_match('/^SELECT \* FROM \S*programme\S* WHERE id = /', $dibiEvent->sql) === 1
            ) {
                $isDownloaded = true;
                $this->createBankPaymentFor($app, $event, $order, BankPayment::STATUS_FRESH);
            }
        };

        self::assertSame(0, $this->expireDue($app, $event));
        self::assertTrue($isDownloaded);
        self::assertSame(['waiting'], $this->orderStatuses($app, $event));
    }

    public function testOrderPaidDuringTheRunIsSkipped(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $first = $this->createPaidIstOnEvent($app, $event, 'first');
        $this->placeOrderDue($app, $event, $first, self::TWO_DAYS_AGO);
        $second = $this->createPaidIstOnEvent($app, $event, 'second');
        $paid = $this->placeOrderDue($app, $event, $second, self::TWO_DAYS_AGO);
        $isPaid = false;
        $this->getService($app, Connection::class)->onEvent[] = function (DibiEvent $dibiEvent) use (
            $app,
            $event,
            &$isPaid,
        ): void {
            if ($isPaid === false && $dibiEvent->type === DibiEvent::COMMIT) {
                $isPaid = true;
                $this->payNewestOrder($app, $event);
            }
        };

        $emails = $this->captureEmails($app, fn () => self::assertSame(1, $this->expireDue($app, $event)));

        self::assertTrue($isPaid);
        self::assertSame([$first->getUserButNotNull()->email], $this->recipientsOf($emails));
        self::assertSame(['paid', 'expired'], $this->orderStatuses($app, $event));
        self::assertSame(1, $this->countTaken($app, $this->enrolmentOf($paid)->programme));
    }

    public function testFailedEmailDoesNotStopTheNextOrder(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $first = $this->createPaidIstOnEvent($app, $event, 'first');
        $this->placeOrderDue($app, $event, $first, self::TWO_DAYS_AGO);
        $second = $this->createPaidIstOnEvent($app, $event, 'second');
        $this->placeOrderDue($app, $event, $second, self::TWO_DAYS_AGO);
        $this->failSending(
            $app,
            new TransportException('mail server is down'),
            $first->getUserButNotNull()->email,
        );
        $this->expectLog(Level::Error, 'Failed to send an email');
        $sentTo = $this->captureSentMessageRecipients($app);

        self::assertSame(2, $this->expireDue($app, $event));

        self::assertSame(['expired', 'expired'], $this->orderStatuses($app, $event));
        self::assertSame([$second->getUserButNotNull()->email], $sentTo->getArrayCopy());
        self::assertSame(
            ['order-expired'],
            array_column($this->getLoggedContexts('Failed to send an email'), 'templateName'),
        );
    }

    public function testEveryDueOrderExpiresWhenAnExpiryEmailIsBroken(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $first = $this->placeOrderDue(
            $app,
            $event,
            $this->createPaidIstOnEvent($app, $event, 'first'),
            self::TWO_DAYS_AGO,
        );
        $second = $this->placeOrderDue(
            $app,
            $event,
            $this->createPaidIstOnEvent($app, $event, 'second'),
            self::TWO_DAYS_AGO,
        );
        $failure = new RuntimeException('broken template');
        $this->failSending($app, $failure);

        $thrown = null;
        try {
            $this->expireDue($app, $event);
        } catch (RuntimeException $e) {
            $thrown = $e;
        }

        self::assertSame($failure, $thrown);
        self::assertSame(['expired', 'expired'], $this->orderStatuses($app, $event));
        self::assertSame(0, $this->countTaken($app, $this->enrolmentOf($first)->programme));
        self::assertSame(0, $this->countTaken($app, $this->enrolmentOf($second)->programme));
    }

    public function testCommandExpiresOrdersOfEventsWithoutAutomaticPairing(): void
    {
        $app = $this->getTestApp();
        $czechEvent = $this->prepareEvent($app);
        $englishEvent = $this->getTypedTestEvent($app, 'cej', 'cej-expiry');
        self::assertFalse($czechEvent->automaticPaymentPairing);
        self::assertFalse($englishEvent->automaticPaymentPairing);
        $czech = $this->createPaidIstOnEvent($app, $czechEvent, 'czech');
        $this->placeOrderDue($app, $czechEvent, $czech, '2020-01-01 12:00:00');
        $english = $this->createPaidIstOnEvent($app, $englishEvent, 'english');
        $this->placeOrderDue($app, $englishEvent, $english, '2020-01-01 12:00:00');

        $exitCode = null;
        $emails = $this->captureEmails($app, function () use ($app, &$exitCode): void {
            $exitCode = (new CommandTester($this->getService($app, UpdatePaymentsCommand::class)))->execute([]);
        });

        self::assertSame(0, $exitCode);
        self::assertSame(['expired'], $this->orderStatuses($app, $czechEvent));
        self::assertSame(['expired'], $this->orderStatuses($app, $englishEvent));
        self::assertSame(
            [$czech->getUserButNotNull()->email, $english->getUserButNotNull()->email],
            $this->recipientsOf($emails),
        );
        self::assertSame(
            [
                'navigamus37 - Objednávka zrušena, nepřišla platba',
                'cej-expiry - Order cancelled, no payment received',
            ],
            array_map(static fn (Email $email): ?string => $email->getSubject(), $emails),
        );
    }

    #[DataProvider('failedUpdateProvider')]
    public function testCommandKeepsOrdersOfAnEventWhosePaymentsWereNotUpdated(PaymentResult|Throwable $failure): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $this->mutateEventForTest($app->getContainer(), $event, [
            'automaticPaymentPairing' => true,
            'startRegistration' => DateTimeUtils::getDateTime('2000-01-01'),
            'endDay' => DateTimeUtils::getDateTime('2099-01-01'),
        ]);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $order = $this->placeOrderDue($app, $event, $ist, '2020-01-01 12:00:00');
        $programme = $this->enrolmentOf($order)->programme;
        $unpairedEvent = $this->getObrokTestEvent($app);
        $other = $this->createPaidIstOnEvent($app, $unpairedEvent, 'other buyer');
        $this->placeOrderDue($app, $unpairedEvent, $other, '2020-01-01 12:00:00');
        if ($failure instanceof Throwable) {
            $this->expectLog(Level::Error, 'Payment update failed for an event');
        }
        $paymentService = self::createStub(PaymentService::class);
        $paymentService->method('updatePayments')->willReturnOnConsecutiveCalls(
            $failure instanceof Throwable ? self::throwException($failure) : $failure,
            PaymentResult::withMessages([
                new PaymentResultMessage(MessageSeverity::Info, 'flash.info.noNewPayments'),
            ]),
        );
        $tester = new CommandTester($this->createCommand($app, $paymentService));

        $emails = $this->captureEmails($app, fn () => self::assertSame(0, $tester->execute([])));

        self::assertSame(['waiting'], $this->orderStatuses($app, $event));
        self::assertSame(1, $this->countTaken($app, $programme));
        self::assertSame(['expired'], $this->orderStatuses($app, $unpairedEvent));
        self::assertSame([$other->getUserButNotNull()->email], $this->recipientsOf($emails));
        self::assertStringContainsString(
            '[info] order expiry skipped for event navigamus37, payments were not updated',
            $tester->getDisplay(),
        );
        self::assertSame(
            [['eventId' => $event->id]],
            $this->getLoggedContexts('Skipped order expiry, payments of the event were not updated'),
        );

        $emails = $this->captureEmails($app, fn () => self::assertSame(0, $tester->execute([])));

        self::assertSame(['expired'], $this->orderStatuses($app, $event));
        self::assertSame(0, $this->countTaken($app, $programme));
        self::assertSame([$ist->getUserButNotNull()->email], $this->recipientsOf($emails));
    }

    /**
     * @return array<string, array{PaymentResult|Throwable}>
     */
    public static function failedUpdateProvider(): array
    {
        return [
            'bank download failed' => [PaymentResult::withMessages([
                new PaymentResultMessage(MessageSeverity::Error, 'flash.error.fioConnectionFailed'),
            ])],
            'update threw' => [new RuntimeException('bank exploded')],
        ];
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createCommand(App $app, PaymentService $paymentService): UpdatePaymentsCommand
    {
        return new UpdatePaymentsCommand(
            $paymentService,
            $this->getService($app, OrderService::class),
            $this->getService($app, ParticipantOrderRepository::class),
            $this->getService($app, EventRepository::class),
            $this->getService($app, EventScope::class),
            $this->getService($app, CurrentTranslator::class),
            $this->getService($app, LoggerInterface::class),
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function prepareEvent(App $app): Event
    {
        $event = $this->getNavigamusTestEvent($app);
        $this->initializeMailerSettings($app, $event);

        return $event;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function expireDue(App $app, Event $event, ?DateTimeImmutable $now = null): int
    {
        return $this->getService($app, OrderService::class)
            ->expireDue($event, $now ?? DateTimeUtils::getDateTime(self::NOW));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function placeOrderDue(
        App $app,
        Event $event,
        Participant $participant,
        string $due,
        string $programmeStart = '2099-06-05 10:00',
    ): ParticipantOrder {
        $enrolment = $this->getService($app, ProgrammeEnrolmentRepository::class)
            ->create($this->createProgramme($app, $event, $programmeStart), $participant);
        $this->getService($app, OrderService::class)
            ->place($participant, [new OrderLineData('Lezení', new Price(150, 0, 0), $enrolment)]);
        $order = $this->ordersOf($app, $event)[0];
        $order->payment->due = DateTimeUtils::getDateTime($due);
        $this->getService($app, PaymentRepository::class)->persist($order->payment);

        return $order;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createBankPaymentFor(
        App $app,
        Event $event,
        ParticipantOrder $order,
        string $status,
    ): BankPayment {
        $repository = $this->getService($app, BankPaymentRepository::class);
        $bankPayment = $this->createBankPayment($repository, $event);
        $bankPayment->variableSymbol = $order->payment->variableSymbol;
        $bankPayment->status = $status;
        $repository->persist($bankPayment);

        return $bankPayment;
    }

    private function enrolmentOf(ParticipantOrder $order): ProgrammeEnrolment
    {
        $enrolment = array_map(
            static fn (ParticipantOrderLine $line): ?ProgrammeEnrolment => $line->programmeEnrolment,
            array_values($order->lines),
        )[0];
        self::assertNotNull($enrolment);

        return $enrolment;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function countTaken(App $app, Programme $programme): int
    {
        return $this->getService($app, ProgrammeEnrolmentRepository::class)->countActiveForProgramme($programme);
    }

    /**
     * @param App<ContainerInterface> $app
     * @return list<string> newest first
     */
    private function orderStatuses(App $app, Event $event): array
    {
        return array_map(
            static fn (ParticipantOrder $order): string => $order->getStatus()->value,
            $this->ordersOf($app, $event),
        );
    }

    /**
     * @param array<Email> $emails
     * @return list<string>
     */
    private function recipientsOf(array $emails): array
    {
        return array_merge(...array_map(
            static fn (Email $email): array => array_map(
                static fn (Address $address): string => $address->getAddress(),
                array_values($email->getTo()),
            ),
            array_values($emails),
        ));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createProgramme(App $app, Event $event, string $start): Programme
    {
        $programme = new Programme();
        $programme->name = 'Lezení';
        $programme->description = 'description';
        $programme->start = DateTimeUtils::getDateTime($start);
        $programme->end = DateTimeUtils::getDateTime($start)->modify('+2 hours');
        $programme->capacity = 1;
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
