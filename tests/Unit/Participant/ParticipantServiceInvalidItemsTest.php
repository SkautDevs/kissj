<?php

declare(strict_types=1);

namespace Tests\Unit\Participant;

use kissj\Application\DateTimeUtils;
use kissj\BankPayment\BankPaymentRepository;
use kissj\Event\ContentArbiter\ContentArbiterItem;
use kissj\Event\ContentArbiterGuest;
use kissj\Event\ContentArbiterIst;
use kissj\Event\EventRepository;
use kissj\Mailer\FailedEmails;
use kissj\Mailer\Mailer;
use kissj\Mailer\MailerSettings;
use kissj\Order\OrderService;
use kissj\Order\ParticipantOrderLineRepository;
use kissj\Order\ParticipantOrderRepository;
use kissj\Participant\CancellationPolicy;
use kissj\Participant\EntryCodeVisibility;
use kissj\Participant\Guest\Guest;
use kissj\Participant\Ist\Ist;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantService;
use kissj\Participant\Troop\TroopParticipantRepository;
use kissj\Participant\TshirtService;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentService;
use kissj\Payment\QrCodeService;
use kissj\Programme\ProgrammeEnrolmentRepository;
use kissj\Programme\ProgrammeEnrolmentService;
use kissj\Programme\ProgrammePricing;
use kissj\Programme\ProgrammeRepository;
use kissj\Telemetry\Metrics;
use kissj\User\LoginTokenRepository;
use kissj\User\UserRepository;
use kissj\User\UserService;
use Mockery;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class ParticipantServiceInvalidItemsTest extends TestCase
{
    public function testGetInvalidItemsForCloseCollectsMissingAndMalformedFields(): void
    {
        $participant = new Guest();
        // birthDate/telephoneNumber/email are read directly (not via getValueForField),
        // so they must be explicitly initialised - even to null - on a detached entity.
        $participant->birthDate = null;
        $participant->firstName = 'Jan';
        // lastName intentionally left unset - missing required field
        $participant->telephoneNumber = null; // missing required field
        $participant->email = 'not-an-email'; // present but malformed
        $participant->arrivalDate = DateTimeUtils::getDateTime('2026-07-20');
        $participant->departureDate = DateTimeUtils::getDateTime('2026-07-25');

        $invalidItems = $this->getParticipantService()->getInvalidItemsForClose(
            $participant,
            new ContentArbiterGuest(),
        );

        self::assertSame(
            ['lastName', 'telephoneNumber', 'email'],
            array_map(static fn (ContentArbiterItem $item): string => $item->slug, $invalidItems),
        );
    }

    public function testEmptyStringRequiredFieldBlocksIstClose(): void
    {
        $participant = new Ist();
        $participant->birthDate = null;
        $participant->firstName = '';

        $invalidItems = $this->getParticipantService()->getInvalidItemsForClose($participant, new ContentArbiterIst());

        self::assertContains(
            'firstName',
            array_map(static fn (ContentArbiterItem $item): string => $item->slug, $invalidItems),
        );
    }

    public function testIsParticipantDataValidForCloseIsFalseWhenItemsAreInvalid(): void
    {
        $participant = new Guest();
        $participant->birthDate = null;
        $participant->firstName = 'Jan';
        $participant->telephoneNumber = null;
        $participant->email = 'not-an-email';
        $participant->arrivalDate = DateTimeUtils::getDateTime('2026-07-20');
        $participant->departureDate = DateTimeUtils::getDateTime('2026-07-25');

        self::assertFalse(
            $this->getParticipantService()->isParticipantDataValidForClose($participant, new ContentArbiterGuest()),
        );
    }

    public function testGetInvalidItemsForCloseReturnsEmptyListForFullyValidParticipant(): void
    {
        $participant = new Guest();
        $participant->birthDate = null;
        $participant->firstName = 'Jan';
        $participant->lastName = 'Novak';
        $participant->telephoneNumber = '+420123456789';
        $participant->email = 'jan.novak@example.com';
        $participant->arrivalDate = DateTimeUtils::getDateTime('2026-07-20');
        $participant->departureDate = DateTimeUtils::getDateTime('2026-07-25');

        self::assertSame(
            [],
            $this->getParticipantService()->getInvalidItemsForClose($participant, new ContentArbiterGuest()),
        );
        self::assertTrue(
            $this->getParticipantService()->isParticipantDataValidForClose($participant, new ContentArbiterGuest()),
        );
    }

    private function getParticipantService(): ParticipantService
    {
        $metrics = new Metrics();
        // UserService/Mailer are readonly, so Mockery cannot subclass them directly -
        // build real instances from mocked constructor dependencies instead, mirroring
        // the pattern used in tests/Unit/Payment/PaymentServiceTest.php.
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

        $orderService = new OrderService(
            Mockery::mock(ParticipantOrderRepository::class),
            Mockery::mock(ParticipantOrderLineRepository::class),
            Mockery::mock(PaymentRepository::class),
            Mockery::mock(PaymentService::class),
            Mockery::mock(BankPaymentRepository::class),
            Mockery::mock(ParticipantRepository::class),
            Mockery::mock(ProgrammeRepository::class),
            Mockery::mock(ProgrammeEnrolmentRepository::class),
            $mailerMock,
            $metrics,
            Mockery::mock(LoggerInterface::class),
        );

        return new ParticipantService(
            Mockery::mock(ParticipantRepository::class),
            Mockery::mock(TroopParticipantRepository::class),
            Mockery::mock(PaymentService::class),
            new UserService(
                Mockery::mock(LoginTokenRepository::class),
                Mockery::mock(ParticipantRepository::class),
                Mockery::mock(UserRepository::class),
                $mailerMock,
                $metrics,
            ),
            $mailerMock,
            $orderService,
            $metrics,
            // TshirtService is readonly too - same reason as Mailer/UserService above
            new TshirtService(Mockery::mock(TranslatorInterface::class)),
            Mockery::mock(EventRepository::class),
            Mockery::mock(UserRepository::class),
            new ProgrammeEnrolmentService(
                Mockery::mock(ProgrammeRepository::class),
                Mockery::mock(ProgrammeEnrolmentRepository::class),
                Mockery::mock(ParticipantRepository::class),
                Mockery::mock(UserRepository::class),
                $orderService,
                new ProgrammePricing(),
                new Metrics(),
                Mockery::mock(LoggerInterface::class),
            ),
            Mockery::mock(PaymentRepository::class),
            new CancellationPolicy(),
        );
    }
}
