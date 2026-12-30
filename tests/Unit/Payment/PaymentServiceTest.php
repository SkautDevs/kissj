<?php

declare(strict_types=1);

namespace Tests\Unit\Payment;

use kissj\BankPayment\BankPaymentRepository;
use kissj\BankPayment\Banks;
use kissj\BankPayment\BankServiceProvider;
use kissj\Mailer\FailedEmails;
use kissj\Mailer\Mailer;
use kissj\Mailer\MailerSettings;
use kissj\Participant\EntryCodeVisibility;
use kissj\Participant\ParticipantRepository;
use kissj\Payment\PaymentRepository;
use kissj\Payment\QrCodeService;
use kissj\Telemetry\Metrics;
use kissj\User\LoginTokenRepository;
use kissj\User\UserRepository;
use kissj\User\UserService;
use Mockery;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class PaymentServiceTest extends TestCase
{
    public function testGenerateVariableNumber(): void
    {
        $metrics = new Metrics();
        $mailerMock = new Mailer(
            Mockery::mock(MailerInterface::class),
            Mockery::mock(MailerSettings::class),
            Mockery::mock(QrCodeService::class),
            Mockery::mock(TranslatorInterface::class),
            new FailedEmails(),
            Mockery::mock(Logger::class),
            $metrics,
            new EntryCodeVisibility(),
        );
        $paymentService = new PaymentServiceExposed(
            new BankServiceProvider(
                new Banks(),
                Mockery::mock(ContainerInterface::class),
            ),
            Mockery::mock(BankPaymentRepository::class),
            Mockery::mock(PaymentRepository::class),
            Mockery::mock(ParticipantRepository::class),
            new UserService(
                Mockery::mock(LoginTokenRepository::class),
                Mockery::mock(ParticipantRepository::class),
                Mockery::mock(UserRepository::class),
                $mailerMock,
                $metrics,
            ),
            $mailerMock,
            Mockery::mock(Logger::class),
            $metrics,
        );

        for ($i = 0; $i < 100; $i++) {
            $prefix = random_int(1, 9999);
            $variableNumber = $paymentService->generateVariableNumber($prefix);
            self::assertEquals(10, strlen($variableNumber));
            self::assertEquals($prefix, substr($variableNumber, 0, strlen((string)$prefix)));
        }

        for ($i = 0; $i < 10; $i++) {
            $variableNumber = $paymentService->generateVariableNumber(null);
            self::assertEquals(10, strlen($variableNumber));
        }
    }
}
