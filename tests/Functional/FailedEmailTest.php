<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Mailer\FailedEmails;
use kissj\Mailer\Mailer;
use kissj\Mailer\MailerSettings;
use kissj\Participant\EntryCodeVisibility;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRole;
use kissj\Payment\Payment;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentService;
use kissj\Payment\PaymentStatus;
use kissj\Payment\QrCodeService;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeRepository;
use kissj\User\UserStatus;
use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Slim\App;
use Symfony\Component\Mailer\Exception\InvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tests\AppTestCase;

class FailedEmailTest extends AppTestCase
{
    private const string API_KEY = 'failed-email-test-key';

    public function testTransportFailureIsLoggedAndNoted(): void
    {
        $app = $this->getTestApp();
        $participant = $this->prepareParticipant($app, 'recipient@example.com');
        $this->failSending($app, new TransportException('mail server is down'));
        $this->expectLog(Level::Error, 'Failed to send an email');

        $this->getService($app, Mailer::class)->sendDeniedRegistration($participant, 'reason');

        $this->assertFailureLoggedAndNoted($app, $participant, 'recipient@example.com');
    }

    public function testEmptyRecipientAddressIsLoggedAndNoted(): void
    {
        $this->assertAddressFailureIsGraceful('');
    }

    public function testRecipientAddressWithControlCharacterIsLoggedAndNoted(): void
    {
        $this->assertAddressFailureIsGraceful("reci\npient@example.com");
    }

    public function testRefusedUnicodeLocalPartIsLoggedAndNoted(): void
    {
        $app = $this->getTestApp();
        $participant = $this->prepareParticipant($app, 'jiří@example.com');
        $this->failSending($app, new InvalidArgumentException('non-ASCII characters not supported'));
        $this->expectLog(Level::Error, 'Failed to send an email');

        $this->getService($app, Mailer::class)->sendDeniedRegistration($participant, 'reason');

        $this->assertFailureLoggedAndNoted($app, $participant, 'jiří@example.com');
    }

    public function testMailerInvalidArgumentForAnAsciiRecipientStillThrows(): void
    {
        $app = $this->getTestApp();
        $participant = $this->prepareParticipant($app, 'recipient@example.com');
        $this->failSending($app, new InvalidArgumentException('non-ASCII characters not supported'));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('non-ASCII characters not supported');
        $this->getService($app, Mailer::class)->sendDeniedRegistration($participant, 'reason');
    }

    public function testNothingIsNotedWhenTheEmailIsSent(): void
    {
        $app = $this->getTestApp();
        $participant = $this->prepareParticipant($app, 'recipient@example.com');

        $emails = $this->captureEmails(
            $app,
            fn () => $this->getService($app, Mailer::class)->sendDeniedRegistration($participant, 'reason'),
        );

        self::assertCount(1, $emails);
        self::assertTrue($this->getService($app, FailedEmails::class)->isEmpty());
    }

    public function testTemplateErrorStillThrows(): void
    {
        $app = $this->getTestApp();
        $participant = $this->prepareParticipant($app, 'recipient@example.com');
        $this->failSending($app, new RuntimeException('broken template'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('broken template');
        $this->getService($app, Mailer::class)->sendDeniedRegistration($participant, 'reason');
    }

    public function testInvalidSenderAddressStillThrows(): void
    {
        $app = $this->getTestApp();
        $participant = $this->prepareParticipant($app, 'recipient@example.com');
        $this->getService($app, MailerSettings::class)->getEvent()->emailFrom = 'not an address';

        $this->expectException(RfcComplianceException::class);
        $this->expectExceptionMessage('not an address');
        $this->getService($app, Mailer::class)->sendDeniedRegistration($participant, 'reason');
    }

    public function testLoginEmailStillThrowsOnTransportFailure(): void
    {
        $app = $this->getTestApp();
        $user = $this->prepareParticipant($app, 'recipient@example.com')->getUserButNotNull();
        $this->failSending($app, new TransportException('mail server is down'));

        $this->expectException(TransportExceptionInterface::class);
        $this->getService($app, Mailer::class)->sendLoginToken($user, 'https://example.test/login');
    }

    public function testDuePaymentsAreAllCancelledWhenTheirEmailsFail(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->initializeMailerSettings($app, $event);
        $first = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $firstPayment = $this->createOverduePayment($app, $event, $first);
        $second = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $secondPayment = $this->createOverduePayment($app, $event, $second);
        $this->failSending($app, new TransportException('mail server is down'));
        $this->expectLog(Level::Error, 'Failed to send an email');

        $this->getService($app, PaymentService::class)->cancelDuePayments($event);

        self::assertCount(2, $this->getLoggedContexts('Failed to send an email'));
        $paymentRepository = $this->getService($app, PaymentRepository::class);
        self::assertSame(PaymentStatus::Canceled, $paymentRepository->getById($firstPayment->id, $event)->status);
        self::assertSame(PaymentStatus::Canceled, $paymentRepository->getById($secondPayment->id, $event)->status);
        self::assertSame(UserStatus::Open, $this->getFreshParticipant($app, $first)->getUserButNotNull()->status);
        self::assertSame(UserStatus::Open, $this->getFreshParticipant($app, $second)->getUserButNotNull()->status);
    }

    public function testApiEnrolmentWithAFailedEmailWritesNoFlashMessage(): void
    {
        $app = $this->getTestApp();
        $slug = $this->getNavigamusTestEvent($app)->slug;
        $this->openProgrammeEnrolmentWindow($app, $slug);
        $event = $this->authorizeEventForApi($app, $slug, self::API_KEY);
        $sent = $this->createPricedProgramme($app, $event, '+3 days');
        $failed = $this->createPricedProgramme($app, $event, '+4 days');
        $token = bin2hex(random_bytes(32));
        $this->createDeviceSession($app, $this->createPaidIstOnEvent($app, $event, 'buyer'), $token);
        $statusCodeWhenSent = $app->handle($this->createEnrolRequest($sent, $token))->getStatusCode();
        self::assertSame([], $this->getLoggedContexts('Failed to send an email'));
        $this->failSending($app, new TransportException('mail server is down'));
        $this->expectLog(Level::Error, 'Failed to send an email');

        $response = $app->handle($this->createEnrolRequest($failed, $token));

        self::assertSame($statusCodeWhenSent, $response->getStatusCode());
        self::assertCount(2, $this->ordersOf($app, $event));
        self::assertSame(
            ['order-placed'],
            array_column($this->getLoggedContexts('Failed to send an email'), 'templateName'),
        );
        self::assertSame([], $_SESSION['flashMessages'] ?? []);
    }

    #[DataProvider('failureCauseProvider')]
    public function testFailedEmailCountsTheFailedMetricOnly(
        string $recipientEmail,
        string $cause,
        TransportException|InvalidArgumentException $failure,
    ): void {
        $app = $this->getTestApp();
        $participant = $this->prepareParticipant($app, $recipientEmail);
        $this->failSending($app, $failure);
        $this->expectLog(Level::Error, 'Failed to send an email');
        $mailer = new Mailer(
            $this->getService($app, MailerInterface::class),
            $this->getService($app, MailerSettings::class),
            $this->getService($app, QrCodeService::class),
            $this->getService($app, TranslatorInterface::class),
            new FailedEmails(),
            $this->getService($app, LoggerInterface::class),
            $this->expectOneCount('emails.failed', ['template' => 'denial', 'cause' => $cause]),
            $this->getService($app, EntryCodeVisibility::class),
        );

        $mailer->sendDeniedRegistration($participant, 'reason');
    }

    /**
     * @return array<string, array{string, string, TransportException|InvalidArgumentException}>
     */
    public static function failureCauseProvider(): array
    {
        return [
            'mail server is down' => [
                'recipient@example.com',
                'transport',
                new TransportException('mail server is down'),
            ],
            'empty address' => ['', 'address', new TransportException('mail server is down')],
            'refused unicode local part' => [
                'jiří@example.com',
                'address',
                new InvalidArgumentException('non-ASCII characters not supported'),
            ],
        ];
    }

    private function assertAddressFailureIsGraceful(string $recipientEmail): void
    {
        $app = $this->getTestApp();
        $participant = $this->prepareParticipant($app, $recipientEmail);
        $this->expectLog(Level::Error, 'Failed to send an email');

        $emails = $this->captureEmails(
            $app,
            fn () => $this->getService($app, Mailer::class)->sendDeniedRegistration($participant, 'reason'),
        );

        self::assertSame([], $emails);
        $this->assertFailureLoggedAndNoted($app, $participant, $recipientEmail);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function assertFailureLoggedAndNoted(App $app, Participant $participant, string $recipientEmail): void
    {
        $contexts = $this->getLoggedContexts('Failed to send an email');
        self::assertSame(['denial'], array_column($contexts, 'templateName'));
        self::assertSame([$recipientEmail], array_column($contexts, 'recipientEmail'));
        self::assertSame([$participant->id], array_column($contexts, 'participantId'));
        self::assertFalse($this->getService($app, FailedEmails::class)->isEmpty());
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createOverduePayment(App $app, Event $event, Participant $participant): Payment
    {
        $payment = $this->createFinancesPayment(
            $app,
            $event,
            PaymentStatus::Waiting,
            '450',
            participant: $participant,
        );
        $payment->due = DateTimeUtils::getDateTime('-5 days');
        $this->getService($app, PaymentRepository::class)->persist($payment);

        return $payment;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createPricedProgramme(App $app, Event $event, string $start): Programme
    {
        $programme = new Programme();
        $programme->name = 'Lezení';
        $programme->description = 'description';
        $programme->start = DateTimeUtils::getDateTime($start);
        $programme->end = DateTimeUtils::getDateTime($start)->modify('+2 hours');
        $programme->capacity = 10;
        $programme->isAutoenrolled = false;
        $programme->event = $event;
        $programme->section = $this->createProgrammeSection($app->getContainer(), $event);
        $programme->subcamps = [];
        $programme->roles = ParticipantRole::all();
        $programme->prices = ['ist' => 150];
        $this->getService($app, ProgrammeRepository::class)->persist($programme);

        return $programme;
    }

    private function createEnrolRequest(Programme $programme, string $token): ServerRequestInterface
    {
        $request = $this->createApiRequest('/v3/programme/' . $programme->id . '/enrol', self::API_KEY, 'POST')
            ->withHeader('X-Kissj-Device-Session', $token);
        $request->getBody()->write('{"confirmedPrice":150}');

        return $request;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function prepareParticipant(App $app, string $email): Participant
    {
        $event = $this->getNavigamusTestEvent($app);
        $this->initializeMailerSettings($app, $event);

        return $this->createParticipantWithRole($app->getContainer(), 'ist', $event, $email);
    }
}
