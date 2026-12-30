<?php

declare(strict_types=1);

namespace Tests\Unit\Payment;

use h4kuna\Fio\Exceptions\QueueLimit;
use h4kuna\Fio\Exceptions\ServiceUnavailable;
use kissj\Authorization\RefusalException;
use kissj\BankPayment\BankPayment;
use kissj\BankPayment\BankPaymentRepository;
use kissj\BankPayment\Banks;
use kissj\BankPayment\BankServiceProvider;
use kissj\BankPayment\IBankPaymentService;
use kissj\Event\Event;
use kissj\FlashMessages\MessageSeverity;
use kissj\Mailer\FailedEmails;
use kissj\Mailer\Mailer;
use kissj\Mailer\MailerSettings;
use kissj\Participant\EntryCodeVisibility;
use kissj\Participant\ParticipantRepository;
use kissj\Payment\Payment;
use kissj\Payment\PaymentRefusal;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentResult;
use kissj\Payment\PaymentResultMessage;
use kissj\Payment\PaymentService;
use kissj\Payment\PaymentSource;
use kissj\Payment\PaymentStatus;
use kissj\Payment\QrCodeService;
use kissj\Telemetry\Metrics;
use kissj\User\LoginTokenRepository;
use kissj\User\UserRepository;
use kissj\User\UserService;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * confirmPayment() is stubbed on a partial mock so only the pairing decisions are exercised here.
 * The readonly collaborators cannot be Mockery-mocked, so they are built as real instances.
 */
class UpdatePaymentsTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private BankPaymentRepository&MockInterface $bankPaymentRepository;
    private PaymentRepository&MockInterface $paymentRepository;
    private ContainerInterface&MockInterface $container;
    private BankServiceProvider $bankServiceProvider;

    protected function setUp(): void
    {
        // deliberately not shouldIgnoreMissing(): an unexpected persist() must fail the test
        $this->bankPaymentRepository = Mockery::mock(BankPaymentRepository::class);
        $this->paymentRepository = Mockery::mock(PaymentRepository::class);
        $this->paymentRepository->shouldIgnoreMissing();
        $this->container = Mockery::mock(ContainerInterface::class);
        $this->bankServiceProvider = new BankServiceProvider(new Banks(), $this->container);
    }

    private function service(?LoggerInterface $logger = null): PaymentService&MockInterface
    {
        $metrics = new Metrics();
        $mailer = new Mailer(
            Mockery::mock(MailerInterface::class),
            Mockery::mock(MailerSettings::class),
            Mockery::mock(QrCodeService::class),
            Mockery::mock(TranslatorInterface::class),
            new FailedEmails(),
            Mockery::mock(Logger::class),
            $metrics,
            new EntryCodeVisibility(),
        );
        $userService = new UserService(
            Mockery::mock(LoginTokenRepository::class),
            Mockery::mock(ParticipantRepository::class),
            Mockery::mock(UserRepository::class),
            $mailer,
            $metrics,
        );

        $loggerToUse = $logger ?? (Mockery::mock(LoggerInterface::class)->shouldIgnoreMissing());
        assert($loggerToUse instanceof LoggerInterface);

        return Mockery::mock(PaymentService::class, [
            $this->bankServiceProvider,
            $this->bankPaymentRepository,
            $this->paymentRepository,
            Mockery::mock(ParticipantRepository::class)->shouldIgnoreMissing(),
            $userService,
            $mailer,
            $loggerToUse,
            $metrics,
        ])->makePartial();
    }

    private function mockLoggerExpectingCurrencyMismatchWarning(
        string $paymentCurrency,
        string $bankCurrency,
    ): LoggerInterface&MockInterface {
        $loggerMock = Mockery::mock(LoggerInterface::class);
        $loggerMock->shouldIgnoreMissing();
        $loggerMock->shouldReceive('warning')->once()->with(
            'Payment matches variable symbol and price, but not currency, left for manual pairing',
            [
                'paymentId' => 1,
                'paymentCurrency' => $paymentCurrency,
                'bankCurrency' => $bankCurrency,
            ],
        );
        assert($loggerMock instanceof LoggerInterface);

        return $loggerMock;
    }

    private function bankPayment(string $variableSymbol, string $price, ?string $currency = 'CZK'): BankPayment
    {
        $bankPayment = new BankPayment();
        $bankPayment->variableSymbol = $variableSymbol;
        $bankPayment->price = $price;
        if ($currency !== null) {
            $bankPayment->currency = $currency;
        }
        $bankPayment->status = BankPayment::STATUS_FRESH;

        return $bankPayment;
    }

    private function waitingPayment(string $variableSymbol, string $price, string $currency = 'CZK'): Payment
    {
        $payment = new Payment();
        $payment->id = 1;
        $payment->variableSymbol = $variableSymbol;
        $payment->price = $price;
        $payment->currency = $currency;
        $payment->status = PaymentStatus::Waiting;

        return $payment;
    }

    private function assertHasMessage(
        PaymentResult $result,
        MessageSeverity $severity,
        string $key,
        ?string $count = null,
    ): void {
        $match = array_filter(
            $result->messages,
            fn (PaymentResultMessage $m): bool => $m->severity === $severity && $m->translationKey === $key,
        );
        self::assertCount(1, $match, "expected exactly one {$severity->value} message '{$key}'");

        if ($count !== null) {
            $message = array_values($match)[0];
            self::assertSame($count, $message->translationParams['%count%'] ?? null);
        }
    }

    public function testMatchingVsAndPriceConfirmsAndMarksPaired(): void
    {
        $event = new Event();
        $bankPayment = $this->bankPayment('1234567890', '7700');
        $payment = $this->waitingPayment('1234567890', '7700');

        $this->bankPaymentRepository->shouldReceive('getBankPaymentsOrderedWithStatus')->andReturn([$bankPayment]);
        $this->bankPaymentRepository->shouldReceive('persist')->once()->with($bankPayment);
        $this->paymentRepository->shouldReceive('getWaitingPaymentsKeydByVariableSymbols')
            ->andReturn(['1234567890' => $payment]);

        $service = $this->service();
        $service->shouldReceive('confirmPayment')->once()
            ->with($payment, PaymentSource::AutoBankMatch)
            ->andReturn(new PaymentResult());

        $result = $service->updatePayments($event);

        self::assertSame(BankPayment::STATUS_PAIRED, $bankPayment->status);
        $this->assertHasMessage($result, MessageSeverity::Success, 'flash.success.adminPairedPayments', '1');
    }

    public function testRefusedConfirmationLeavesThePairingRunAndTheBankPaymentUnpaired(): void
    {
        $event = new Event();
        $bankPayment = $this->bankPayment('1234567890', '7700');
        $payment = $this->waitingPayment('1234567890', '7700');

        $this->bankPaymentRepository->shouldReceive('getBankPaymentsOrderedWithStatus')->andReturn([$bankPayment]);
        $this->bankPaymentRepository->shouldReceive('persist')->never();
        $this->paymentRepository->shouldReceive('getWaitingPaymentsKeydByVariableSymbols')
            ->andReturn(['1234567890' => $payment]);

        $service = $this->service();
        $service->shouldReceive('confirmPayment')->once()
            ->andThrow(new RefusalException(PaymentRefusal::NotWaiting));

        try {
            $service->updatePayments($event);
            self::fail('The refusal did not leave the pairing run');
        } catch (RefusalException $e) {
            self::assertSame(PaymentRefusal::NotWaiting, $e->refusal->reason);
        }

        self::assertSame(BankPayment::STATUS_FRESH, $bankPayment->status);
    }

    public function testSecondBankPaymentWithSameVariableSymbolIsMarkedUnknown(): void
    {
        $event = new Event();
        $firstBankPayment = $this->bankPayment('1234567890', '7700');
        $secondBankPayment = $this->bankPayment('1234567890', '7700');
        $payment = $this->waitingPayment('1234567890', '7700');

        $this->bankPaymentRepository->shouldReceive('getBankPaymentsOrderedWithStatus')
            ->andReturn([$firstBankPayment, $secondBankPayment]);
        $this->bankPaymentRepository->shouldReceive('persist')->once()->with($firstBankPayment);
        $this->bankPaymentRepository->shouldReceive('persist')->once()->with($secondBankPayment);
        $this->paymentRepository->shouldReceive('getWaitingPaymentsKeydByVariableSymbols')
            ->andReturn(['1234567890' => $payment]);

        $service = $this->service();
        $service->shouldReceive('confirmPayment')->once()
            ->with($payment, PaymentSource::AutoBankMatch)
            ->andReturn(new PaymentResult());

        $result = $service->updatePayments($event);

        self::assertSame(BankPayment::STATUS_PAIRED, $firstBankPayment->status);
        self::assertSame(BankPayment::STATUS_UNKNOWN, $secondBankPayment->status);
        $this->assertHasMessage($result, MessageSeverity::Success, 'flash.success.adminPairedPayments', '1');
        $this->assertHasMessage($result, MessageSeverity::Info, 'flash.info.adminPaymentsUnrecognized', '1');
    }

    public function testMatchingVsButDifferentPriceMarksUnknown(): void
    {
        $event = new Event();
        $bankPayment = $this->bankPayment('1234567890', '999');
        $payment = $this->waitingPayment('1234567890', '7700');

        $this->bankPaymentRepository->shouldReceive('getBankPaymentsOrderedWithStatus')->andReturn([$bankPayment]);
        $this->bankPaymentRepository->shouldReceive('persist')->once()->with($bankPayment);
        $this->paymentRepository->shouldReceive('getWaitingPaymentsKeydByVariableSymbols')
            ->andReturn(['1234567890' => $payment]);

        $service = $this->service();
        $service->shouldReceive('confirmPayment')->never();

        $result = $service->updatePayments($event);

        self::assertSame(BankPayment::STATUS_UNKNOWN, $bankPayment->status);
        $this->assertHasMessage($result, MessageSeverity::Info, 'flash.info.adminPaymentsUnrecognized', '1');
    }

    public function testNoMatchingVariableSymbolMarksUnknown(): void
    {
        $event = new Event();
        $bankPayment = $this->bankPayment('0000000000', '7700');

        $this->bankPaymentRepository->shouldReceive('getBankPaymentsOrderedWithStatus')->andReturn([$bankPayment]);
        $this->bankPaymentRepository->shouldReceive('persist')->once()->with($bankPayment);
        $this->paymentRepository->shouldReceive('getWaitingPaymentsKeydByVariableSymbols')->andReturn([]);

        $service = $this->service();
        $service->shouldReceive('confirmPayment')->never();

        $result = $service->updatePayments($event);

        self::assertSame(BankPayment::STATUS_UNKNOWN, $bankPayment->status);
        $this->assertHasMessage($result, MessageSeverity::Info, 'flash.info.adminPaymentsUnrecognized', '1');
    }

    public function testOnlyLimitPaymentsAreProcessedPerRun(): void
    {
        $event = new Event();
        $bankPayments = [];
        for ($i = 0; $i < 12; $i++) {
            $bankPayments[] = $this->bankPayment(str_pad((string)$i, 10, '0', STR_PAD_LEFT), '7700');
        }

        $this->bankPaymentRepository->shouldReceive('getBankPaymentsOrderedWithStatus')->andReturn($bankPayments);
        for ($i = 0; $i < 10; $i++) {
            $this->bankPaymentRepository->shouldReceive('persist')->once()->with($bankPayments[$i]);
        }
        $this->paymentRepository->shouldReceive('getWaitingPaymentsKeydByVariableSymbols')->andReturn([]);

        $service = $this->service();
        $service->shouldReceive('confirmPayment')->never();

        $service->updatePayments($event, 10);

        for ($i = 0; $i < 10; $i++) {
            self::assertSame(
                BankPayment::STATUS_UNKNOWN,
                $bankPayments[$i]->status,
                "payment {$i} should be processed",
            );
        }
        self::assertSame(BankPayment::STATUS_FRESH, $bankPayments[10]->status, 'payment beyond the limit stays fresh');
        self::assertSame(BankPayment::STATUS_FRESH, $bankPayments[11]->status, 'payment beyond the limit stays fresh');
    }

    public function testNoFreshPaymentsFetchesNewOnesFromBank(): void
    {
        $event = new Event();
        $event->bankSlug = 'fio';

        $bankService = Mockery::mock(IBankPaymentService::class);
        $bankService->shouldReceive('getAndSafeFreshPaymentsFromBank')->with($event)->andReturn(3);
        $this->container->shouldReceive('get')->andReturn($bankService);
        $this->bankPaymentRepository->shouldReceive('getBankPaymentsOrderedWithStatus')->andReturn([]);

        $result = $this->service()->updatePayments($event);

        $this->assertHasMessage($result, MessageSeverity::Info, 'flash.info.newPayments', '3');
    }

    public function testNoFreshPaymentsAndNothingNewFromBank(): void
    {
        $event = new Event();
        $event->bankSlug = 'fio';

        $bankService = Mockery::mock(IBankPaymentService::class);
        $bankService->shouldReceive('getAndSafeFreshPaymentsFromBank')->andReturn(0);
        $this->container->shouldReceive('get')->andReturn($bankService);
        $this->bankPaymentRepository->shouldReceive('getBankPaymentsOrderedWithStatus')->andReturn([]);

        $result = $this->service()->updatePayments($event);

        $this->assertHasMessage($result, MessageSeverity::Info, 'flash.info.noNewPayments');
    }

    public function testBankUnavailableReturnsErrorMessage(): void
    {
        $event = new Event();
        $event->id = 1;
        $event->bankSlug = 'fio';

        $bankService = Mockery::mock(IBankPaymentService::class);
        $bankService->shouldReceive('getAndSafeFreshPaymentsFromBank')->andThrow(new ServiceUnavailable('bank down'));
        $this->container->shouldReceive('get')->andReturn($bankService);
        $this->bankPaymentRepository->shouldReceive('getBankPaymentsOrderedWithStatus')->andReturn([]);

        $result = $this->service()->updatePayments($event);

        $this->assertHasMessage($result, MessageSeverity::Error, 'flash.error.fioConnectionFailed');
    }

    public function testBankQueueLimitReturnsErrorMessage(): void
    {
        $event = new Event();
        $event->id = 1;
        $event->bankSlug = 'fio';

        $bankService = Mockery::mock(IBankPaymentService::class);
        $bankService->shouldReceive('getAndSafeFreshPaymentsFromBank')->andThrow(new QueueLimit('queue full'));
        $this->container->shouldReceive('get')->andReturn($bankService);
        $this->bankPaymentRepository->shouldReceive('getBankPaymentsOrderedWithStatus')->andReturn([]);

        $result = $this->service()->updatePayments($event);

        $this->assertHasMessage($result, MessageSeverity::Error, 'flash.error.fioConnectionFailed');
    }

    public function testNormalizedCurrencyMatchConfirms(): void
    {
        $event = new Event();
        $bankPayment = $this->bankPayment('1234567890', '7700', 'CZK');
        $payment = $this->waitingPayment('1234567890', '7700', 'Kč');

        $this->bankPaymentRepository->shouldReceive('getBankPaymentsOrderedWithStatus')->andReturn([$bankPayment]);
        $this->bankPaymentRepository->shouldReceive('persist')->once()->with($bankPayment);
        $this->paymentRepository->shouldReceive('getWaitingPaymentsKeydByVariableSymbols')
            ->andReturn(['1234567890' => $payment]);

        $service = $this->service();
        $service->shouldReceive('confirmPayment')->once()
            ->with($payment, PaymentSource::AutoBankMatch)
            ->andReturn(new PaymentResult());

        $result = $service->updatePayments($event);

        self::assertSame(BankPayment::STATUS_PAIRED, $bankPayment->status);
        $this->assertHasMessage($result, MessageSeverity::Success, 'flash.success.adminPairedPayments', '1');
    }

    public function testCurrencyMismatchMarksUnknownAndLogsWarning(): void
    {
        $event = new Event();
        $bankPayment = $this->bankPayment('1234567890', '7700', 'EUR');
        $payment = $this->waitingPayment('1234567890', '7700', 'Kč');

        $this->bankPaymentRepository->shouldReceive('getBankPaymentsOrderedWithStatus')->andReturn([$bankPayment]);
        $this->bankPaymentRepository->shouldReceive('persist')->once()->with($bankPayment);
        $this->paymentRepository->shouldReceive('getWaitingPaymentsKeydByVariableSymbols')
            ->andReturn(['1234567890' => $payment]);

        $service = $this->service($this->mockLoggerExpectingCurrencyMismatchWarning('Kč', 'EUR'));
        $service->shouldReceive('confirmPayment')->never();

        $result = $service->updatePayments($event);

        self::assertSame(BankPayment::STATUS_UNKNOWN, $bankPayment->status);
        $this->assertHasMessage($result, MessageSeverity::Info, 'flash.info.adminPaymentsUnrecognized', '1');
    }

    public function testNullBankCurrencyMarksUnknown(): void
    {
        $event = new Event();
        $bankPayment = $this->bankPayment('1234567890', '7700', null);
        $payment = $this->waitingPayment('1234567890', '7700', 'Kč');

        $this->bankPaymentRepository->shouldReceive('getBankPaymentsOrderedWithStatus')->andReturn([$bankPayment]);
        $this->bankPaymentRepository->shouldReceive('persist')->once()->with($bankPayment);
        $this->paymentRepository->shouldReceive('getWaitingPaymentsKeydByVariableSymbols')
            ->andReturn(['1234567890' => $payment]);

        $service = $this->service();
        $service->shouldReceive('confirmPayment')->never();

        $service->updatePayments($event);

        self::assertSame(BankPayment::STATUS_UNKNOWN, $bankPayment->status);
    }

    public function testUnnormalizablePaymentCurrencyMarksUnknownAndLogsWarning(): void
    {
        $event = new Event();
        $bankPayment = $this->bankPayment('1234567890', '7700', 'CZK');
        $payment = $this->waitingPayment('1234567890', '7700', 'Kc$');

        $this->bankPaymentRepository->shouldReceive('getBankPaymentsOrderedWithStatus')->andReturn([$bankPayment]);
        $this->bankPaymentRepository->shouldReceive('persist')->once()->with($bankPayment);
        $this->paymentRepository->shouldReceive('getWaitingPaymentsKeydByVariableSymbols')
            ->andReturn(['1234567890' => $payment]);

        $service = $this->service($this->mockLoggerExpectingCurrencyMismatchWarning('Kc$', 'CZK'));
        $service->shouldReceive('confirmPayment')->never();

        $service->updatePayments($event);

        self::assertSame(BankPayment::STATUS_UNKNOWN, $bankPayment->status);
    }

    // previously pinned buggy behavior (PAY-3); now fixed to require currency match
    public function testCurrencyMismatchPreventsAutoPairing(): void
    {
        $event = new Event();
        $bankPayment = $this->bankPayment('1234567890', '350', 'CZK');
        $payment = $this->waitingPayment('1234567890', '350', 'EUR');

        $this->bankPaymentRepository->shouldReceive('getBankPaymentsOrderedWithStatus')->andReturn([$bankPayment]);
        $this->bankPaymentRepository->shouldReceive('persist')->once()->with($bankPayment);
        $this->paymentRepository->shouldReceive('getWaitingPaymentsKeydByVariableSymbols')
            ->andReturn(['1234567890' => $payment]);

        $service = $this->service($this->mockLoggerExpectingCurrencyMismatchWarning('EUR', 'CZK'));
        $service->shouldReceive('confirmPayment')->never();

        $service->updatePayments($event);

        self::assertSame(BankPayment::STATUS_UNKNOWN, $bankPayment->status);
    }
}
