<?php

declare(strict_types=1);

namespace Tests\Functional;

use Closure;
use Dibi\DriverException;
use kissj\Application\DateTimeUtils;
use kissj\BankPayment\BankPayment;
use kissj\BankPayment\BankPaymentRepository;
use kissj\BankPayment\BankServiceProvider;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\FlashMessages\MessageSeverity;
use kissj\Mailer\Mailer;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantService;
use kissj\Payment\Payment;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentResult;
use kissj\Payment\PaymentService;
use kissj\Payment\PaymentStatus;
use kissj\Telemetry\Metrics;
use kissj\User\UserRepository;
use kissj\User\UserService;
use kissj\User\UserStatus;
use LeanMapper\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Slim\App;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\EventListener\MessageLoggerListener;
use Tests\AppTestCase;

class PaymentConfirmationTest extends AppTestCase
{
    private const string PAID_SUBJECT = 'email.payment-successful.subject';
    private const string PAY_MORE_SUBJECT = 'email.payment-successful-pay-more.subject';
    private const string CANCELLED_SUBJECT = 'email.cancel-payment.subject';

    public function testFirstOfTwoWaitingPaymentsLeavesTheParticipantApproved(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $first = $this->createWaitingPayment($app, $event, $participant, '450');
        $second = $this->createWaitingPayment($app, $event, $participant, '300');

        $emails = $this->captureEmails($app, fn () => self::assertPartialResult(
            $this->confirm($app, $event, $first),
        ));

        self::assertSame('approved', $this->freshUserStatus($app, $participant));
        self::assertSame('paid', $this->freshPaymentStatus($app, $event, $first));
        self::assertSame('waiting', $this->freshPaymentStatus($app, $event, $second));
        self::assertNull($this->getFreshParticipant($app, $participant)->registrationPayDate);
        self::assertSame(
            [$this->mailSubject($app, $event, self::PAY_MORE_SUBJECT)],
            $this->subjectsSentTo($emails, $participant),
        );
    }

    public function testSecondOfTwoWaitingPaymentsMakesTheParticipantPaid(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $first = $this->createWaitingPayment($app, $event, $participant, '450');
        $second = $this->createWaitingPayment($app, $event, $participant, '300');
        $this->confirm($app, $event, $first);

        $emails = $this->captureEmails($app, function () use ($app, $event, $second): void {
            $result = $this->confirm($app, $event, $second);

            self::assertCount(1, $result->messages);
            self::assertSame('flash.success.confirmPayment', $result->messages[0]->translationKey);
        });

        self::assertSame('paid', $this->freshUserStatus($app, $participant));
        self::assertSame('paid', $this->freshPaymentStatus($app, $event, $first));
        self::assertSame('paid', $this->freshPaymentStatus($app, $event, $second));
        self::assertNotNull($this->getFreshParticipant($app, $participant)->registrationPayDate);
        self::assertSame(
            [$this->mailSubject($app, $event, self::PAID_SUBJECT)],
            $this->subjectsSentTo($emails, $participant),
        );
    }

    public function testAdminSeesTheInfoMessageAfterAPartialConfirmation(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $first = $this->createWaitingPayment($app, $event, $participant, '450');
        $this->createWaitingPayment($app, $event, $participant, '300');

        $app = $this->loginAdminForEvent($app, $event);
        $followed = $this->requestFollowingRedirects($this->createRequest(
            '/v2/event/' . $event->slug . '/admin/payments/confirmPayment/' . $first->id,
            'POST',
        ));

        self::assertSame('approved', $this->freshUserStatus($app, $participant));
        self::assertContains(
            ['type' => 'info', 'message' => $this->translate($app, 'flash.info.confirmPaymentPartial')],
            $followed->shownMessages,
        );
    }

    public function testAdminGetsTheNoticeFromTheApiAfterAPartialConfirmation(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $first = $this->createWaitingPayment($app, $event, $participant, '450');
        $this->createWaitingPayment($app, $event, $participant, '300');

        $app = $this->loginAdminForEvent($app, $event);
        $response = $app->handle($this->createRequest(
            '/v3/event/' . $event->slug . '/admin/payments/confirmPayment/' . $first->id,
            'POST',
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['notices' => [$this->translate($app, 'flash.info.confirmPaymentPartial')]],
            json_decode((string)$response->getBody(), true),
        );
        self::assertSame('approved', $this->freshUserStatus($app, $participant));
    }

    #[DataProvider('pairingOrders')]
    public function testPairingRunConfirmsBothPaymentsOfOneParticipant(bool $isOtherParticipantFirst): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $first = $this->createWaitingPayment($app, $event, $participant, '450');
        $second = $this->createWaitingPayment($app, $event, $participant, '300');
        $other = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $otherPayment = $this->createWaitingPayment($app, $event, $other, '700');
        $processingOrder = $isOtherParticipantFirst
            ? [$otherPayment, $first, $second]
            : [$first, $second, $otherPayment];
        $insertOrder = array_reverse($processingOrder);
        $bankPayments = array_map(
            fn (Payment $payment): BankPayment => $this->createMatchingBankPayment($app, $event, $payment),
            $insertOrder,
        );

        $emails = $this->captureEmails(
            $app,
            fn () => $this->getService($app, PaymentService::class)->updatePayments($event),
        );

        self::assertSame('paid', $this->freshUserStatus($app, $participant));
        self::assertSame('paid', $this->freshUserStatus($app, $other));
        self::assertSame('paid', $this->freshPaymentStatus($app, $event, $first));
        self::assertSame('paid', $this->freshPaymentStatus($app, $event, $second));
        self::assertSame('paid', $this->freshPaymentStatus($app, $event, $otherPayment));
        self::assertSame(
            [
                $this->mailSubject($app, $event, self::PAY_MORE_SUBJECT),
                $this->mailSubject($app, $event, self::PAID_SUBJECT),
            ],
            $this->subjectsSentTo($emails, $participant),
        );
        self::assertSame(
            [$this->mailSubject($app, $event, self::PAID_SUBJECT)],
            $this->subjectsSentTo($emails, $other),
        );
        $bankPaymentRepository = $this->getService($app, BankPaymentRepository::class);
        foreach ($bankPayments as $bankPayment) {
            self::assertSame(
                BankPayment::STATUS_PAIRED,
                $bankPaymentRepository->getById($bankPayment->id, $event)->status,
            );
        }
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function pairingOrders(): array
    {
        return [
            'two payments taken first' => [false],
            'another participant taken first' => [true],
        ];
    }

    public function testTroopParticipantsStayUnpaidAfterAPartialConfirmation(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTroopEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Approved);
        $troopParticipant = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Approved);
        $this->tieToTroop($app, $troopParticipant, $leader);
        $first = $this->createWaitingPayment($app, $event, $leader, '450');
        $this->createWaitingPayment($app, $event, $leader, '300');

        $this->confirm($app, $event, $first);

        self::assertSame('approved', $this->freshUserStatus($app, $leader));
        self::assertSame('approved', $this->freshUserStatus($app, $troopParticipant));
    }

    public function testCancellingTheOnlyWaitingPaymentClosesTheParticipantWhenTheListWasReadBefore(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $payment = $this->loadPayment($app, $event, $this->createWaitingPayment($app, $event, $participant, '450'));
        $this->loadPaymentListBeforeTheAction($payment);

        $this->getService($app, ParticipantService::class)->cancelPayment($payment, 'reason');

        self::assertSame('closed', $this->freshUserStatus($app, $participant));
    }

    public function testCancellingOneOfTwoWaitingPaymentsKeepsTheParticipantApproved(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $first = $this->createWaitingPayment($app, $event, $participant, '450');
        $this->createWaitingPayment($app, $event, $participant, '300');

        $this->getService($app, ParticipantService::class)
            ->cancelPayment($this->loadPayment($app, $event, $first), 'reason');

        self::assertSame('approved', $this->freshUserStatus($app, $participant));
    }

    public function testCancellingTheWaitingPaymentBesideAPaidOneMakesTheParticipantPaid(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $this->createFinancesPayment($app, $event, PaymentStatus::Paid, '450', participant: $participant);
        $payment = $this->loadPayment($app, $event, $this->createWaitingPayment($app, $event, $participant, '300'));
        $this->loadPaymentListBeforeTheAction($payment);

        $emails = $this->captureEmails(
            $app,
            fn () => $this->getService($app, ParticipantService::class)->cancelPayment($payment, 'reason'),
        );

        self::assertSame('paid', $this->freshUserStatus($app, $participant));
        self::assertNotNull($this->getFreshParticipant($app, $participant)->registrationPayDate);
        self::assertSame(
            [
                $this->mailSubject($app, $event, self::CANCELLED_SUBJECT),
                $this->mailSubject($app, $event, self::PAID_SUBJECT),
            ],
            $this->subjectsSentTo($emails, $participant),
        );
    }

    public function testCancellingTheSecondPaymentAfterConfirmingTheFirstFinishesTheRegistration(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $first = $this->createWaitingPayment($app, $event, $participant, '450');
        $second = $this->createWaitingPayment($app, $event, $participant, '300');

        $emails = $this->captureEmails($app, function () use ($app, $event, $first, $second): void {
            $this->confirm($app, $event, $first);
            $this->getService($app, ParticipantService::class)
                ->cancelPayment($this->loadPayment($app, $event, $second), 'reason');
        });

        self::assertSame('paid', $this->freshUserStatus($app, $participant));
        self::assertNotNull($this->getFreshParticipant($app, $participant)->registrationPayDate);
        self::assertSame(
            [
                $this->mailSubject($app, $event, self::PAY_MORE_SUBJECT),
                $this->mailSubject($app, $event, self::CANCELLED_SUBJECT),
                $this->mailSubject($app, $event, self::PAID_SUBJECT),
            ],
            $this->subjectsSentTo($emails, $participant),
        );
    }

    public function testCancellingBesideAPaidPaymentKeepsTheExistingPayDate(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $participant->registrationPayDate = DateTimeUtils::getDateTime('2020-05-06 12:00:00');
        $this->getService($app, ParticipantRepository::class)->persist($participant);
        $payDate = $this->getFreshParticipant($app, $participant)->registrationPayDate;
        $this->createFinancesPayment($app, $event, PaymentStatus::Paid, '450', participant: $participant);
        $payment = $this->loadPayment($app, $event, $this->createWaitingPayment($app, $event, $participant, '300'));

        $emails = $this->captureEmails(
            $app,
            fn () => $this->getService($app, ParticipantService::class)->cancelPayment($payment, 'reason'),
        );

        self::assertSame('paid', $this->freshUserStatus($app, $participant));
        self::assertEquals($payDate, $this->getFreshParticipant($app, $participant)->registrationPayDate);
        self::assertSame(
            [$this->mailSubject($app, $event, self::CANCELLED_SUBJECT)],
            $this->subjectsSentTo($emails, $participant),
        );
    }

    public function testCancellingBesideAPaidPaymentMakesTroopParticipantsPaid(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTroopEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Approved);
        $troopParticipant = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Approved);
        $this->tieToTroop($app, $troopParticipant, $leader);
        $this->createFinancesPayment($app, $event, PaymentStatus::Paid, '450', participant: $leader);
        $payment = $this->createWaitingPayment($app, $event, $leader, '300');

        $this->getService($app, ParticipantService::class)
            ->cancelPayment($this->loadPayment($app, $event, $payment), 'reason');

        self::assertSame('paid', $this->freshUserStatus($app, $troopParticipant));
        self::assertNotNull($this->getFreshParticipant($app, $troopParticipant)->registrationPayDate);
    }

    public function testChangingThePriceToZeroMakesTheParticipantPaid(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $payment = $this->loadPayment($app, $event, $this->createWaitingPayment($app, $event, $participant, '450'));
        $this->loadPaymentListBeforeTheAction($payment);

        $newPayment = $this->getService($app, ParticipantService::class)->changePaymentPrice($payment, 0, 'reason');

        self::assertSame('paid', $this->freshUserStatus($app, $participant));
        self::assertSame('canceled', $this->freshPaymentStatus($app, $event, $payment));
        self::assertSame('paid', $this->freshPaymentStatus($app, $event, $newPayment));
    }

    public function testConfirmingAPaymentPaidBehindTheEntityIsRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $payment = $this->createWaitingPayment($app, $event, $participant, '450');
        $loadedFirst = $this->loadPayment($app, $event, $payment);
        $loadedSecond = $this->loadPayment($app, $event, $payment);
        $paymentService = $this->buildPaymentService(
            $app,
            $this->expectOneCount('payments.confirmed', ['source' => 'unknown']),
        );

        $emails = $this->captureEmails($app, function () use ($paymentService, $loadedFirst, $loadedSecond): void {
            $paymentService->confirmPayment($loadedFirst);

            self::assertSame('waiting', $loadedSecond->status->value);
            $this->assertRefusedWith('notWaiting', fn () => $paymentService->confirmPayment($loadedSecond));
        });

        self::assertSame(
            [$this->mailSubject($app, $event, self::PAID_SUBJECT)],
            $this->subjectsSentTo($emails, $participant),
        );
        self::assertSame('paid', $this->freshUserStatus($app, $participant));
        self::assertNotNull($this->loadPayment($app, $event, $payment)->paidAt);
    }

    public function testCancellingAPaymentPaidBehindTheEntityIsRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $payment = $this->createWaitingPayment($app, $event, $participant, '450');
        $loadedFirst = $this->loadPayment($app, $event, $payment);
        $loadedSecond = $this->loadPayment($app, $event, $payment);

        $emails = $this->captureEmails($app, function () use ($app, $loadedFirst, $loadedSecond): void {
            $this->getService($app, PaymentService::class)->confirmPayment($loadedFirst);

            self::assertSame('waiting', $loadedSecond->status->value);
            $this->assertRefusedWith(
                'notWaiting',
                fn () => $this->getService($app, ParticipantService::class)->cancelPayment($loadedSecond, 'reason'),
            );
        });

        self::assertSame('paid', $this->freshPaymentStatus($app, $event, $payment));
        self::assertSame('paid', $this->freshUserStatus($app, $participant));
        self::assertSame(
            [$this->mailSubject($app, $event, self::PAID_SUBJECT)],
            $this->subjectsSentTo($emails, $participant),
        );
    }

    public function testConfirmingAPaymentCancelledBehindTheEntityIsRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $payment = $this->createWaitingPayment($app, $event, $participant, '450');
        $loadedFirst = $this->loadPayment($app, $event, $payment);
        $loadedSecond = $this->loadPayment($app, $event, $payment);

        $emails = $this->captureEmails($app, function () use ($app, $loadedFirst, $loadedSecond): void {
            $this->getService($app, ParticipantService::class)->cancelPayment($loadedFirst, 'reason');

            self::assertSame('waiting', $loadedSecond->status->value);
            $this->assertRefusedWith(
                'notWaiting',
                fn () => $this->getService($app, PaymentService::class)->confirmPayment($loadedSecond),
            );
        });

        self::assertSame('canceled', $this->freshPaymentStatus($app, $event, $payment));
        self::assertSame('closed', $this->freshUserStatus($app, $participant));
        self::assertSame(
            [$this->mailSubject($app, $event, self::CANCELLED_SUBJECT)],
            $this->subjectsSentTo($emails, $participant),
        );
    }

    public function testCancellingAPaymentWritesWhenItWasUpdated(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $payment = $this->createWaitingPayment($app, $event, $participant, '450');
        $this->getService($app, Connection::class)
            ->update('payment', ['updated_at' => '2020-01-01T00:00:00+01:00'])
            ->where('id = %i', $payment->id)
            ->execute();

        $this->getService($app, ParticipantService::class)
            ->cancelPayment($this->loadPayment($app, $event, $payment), 'reason');

        self::assertGreaterThan('2020-01-02', $this->loadPayment($app, $event, $payment)->updatedAt?->format('Y-m-d'));
    }

    public function testPaymentStaysWaitingWhenItsPayDateCannotBeSaved(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $payment = $this->createWaitingPayment($app, $event, $participant, '450');
        $this->getService($app, Connection::class)->nativeQuery(
            'CREATE TRIGGER refuse_paid_at BEFORE UPDATE OF paid_at ON payment'
            . " BEGIN SELECT RAISE(ABORT, 'paid_at refused'); END",
        );

        try {
            $this->confirm($app, $event, $payment);
            self::fail('The pay date was saved');
        } catch (DriverException $e) {
            self::assertStringContainsString('paid_at refused', $e->getMessage());
        }

        self::assertSame('waiting', $this->freshPaymentStatus($app, $event, $payment));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function buildPaymentService(App $app, Metrics $metrics): PaymentService
    {
        return new PaymentService(
            $this->getService($app, BankServiceProvider::class),
            $this->getService($app, BankPaymentRepository::class),
            $this->getService($app, PaymentRepository::class),
            $this->getService($app, ParticipantRepository::class),
            $this->getService($app, UserService::class),
            $this->getService($app, Mailer::class),
            $this->getService($app, LoggerInterface::class),
            $metrics,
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
    private function createWaitingPayment(App $app, Event $event, Participant $participant, string $price): Payment
    {
        return $this->createFinancesPayment($app, $event, PaymentStatus::Waiting, $price, participant: $participant);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createMatchingBankPayment(App $app, Event $event, Payment $payment): BankPayment
    {
        $bankPayment = new BankPayment();
        $bankPayment->event = $event;
        $bankPayment->bankId = bin2hex(random_bytes(4));
        $bankPayment->status = BankPayment::STATUS_FRESH;
        $bankPayment->variableSymbol = $payment->variableSymbol;
        $bankPayment->price = $payment->price;
        $bankPayment->currency = 'CZK';
        $this->getService($app, BankPaymentRepository::class)->persist($bankPayment);

        return $bankPayment;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function loadPayment(App $app, Event $event, Payment $payment): Payment
    {
        return $this->getService($app, PaymentRepository::class)->getById($payment->id, $event);
    }

    private function loadPaymentListBeforeTheAction(Payment $payment): void
    {
        $participant = $payment->participant;
        self::assertInstanceOf(Participant::class, $participant);
        self::assertGreaterThan(0, $participant->countWaitingPayments());
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function confirm(App $app, Event $event, Payment $payment): PaymentResult
    {
        return $this->getService($app, PaymentService::class)
            ->confirmPayment($this->loadPayment($app, $event, $payment));
    }

    private static function assertPartialResult(PaymentResult $result): void
    {
        self::assertCount(1, $result->messages);
        self::assertSame(MessageSeverity::Info, $result->messages[0]->severity);
        self::assertSame('flash.info.confirmPaymentPartial', $result->messages[0]->translationKey);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function freshUserStatus(App $app, Participant $participant): string
    {
        return $this->getService($app, UserRepository::class)->get(
            $participant->getUserButNotNull()->id,
        )->status->value;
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
     * @param Closure(): mixed $send
     * @return list<TemplatedEmail>
     */
    private function captureEmails(App $app, Closure $send): array
    {
        $messageLogger = new MessageLoggerListener();
        $this->getService($app, EventDispatcherInterface::class)->addSubscriber($messageLogger);

        $send();

        $emails = [];
        foreach ($messageLogger->getEvents()->getEvents() as $event) {
            $message = $event->getMessage();
            self::assertInstanceOf(TemplatedEmail::class, $message);
            $emails[] = $message;
        }

        return $emails;
    }

    /**
     * @param list<TemplatedEmail> $emails
     * @return list<string>
     */
    private function subjectsSentTo(array $emails, Participant $participant): array
    {
        $address = $participant->getUserButNotNull()->email;

        return array_values(array_map(
            static fn (TemplatedEmail $email): string => (string)$email->getSubject(),
            array_filter(
                $emails,
                static fn (TemplatedEmail $email): bool => $email->getTo()[0]->getAddress() === $address,
            ),
        ));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function mailSubject(App $app, Event $event, string $translationKey): string
    {
        return $event->readableName . ' - ' . $this->translate($app, $translationKey);
    }
}
