<?php

declare(strict_types=1);

namespace Tests\Functional;

use Closure;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Participant\Admin\PaymentTransferService;
use kissj\Participant\ParticipantService;
use kissj\Payment\PaymentService;
use kissj\User\UserStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Slim\App;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\EventListener\MessageLoggerListener;
use Tests\AppTestCase;

/**
 * Goes through the services that send the emails, so a participant whose status is stale at that moment
 * would fail here.
 */
class EntryCodeEmailTest extends AppTestCase
{
    private const string QR_IMAGE = 'cid:qr_info';

    #[DataProvider('eventTypes')]
    public function testThePaidMailCarriesTheEntryCodeWhereTheEventShowsIt(string $eventType, bool $isShown): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app, $eventType);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $paymentService = $this->getService($app, PaymentService::class);
        $payment = $paymentService->createAndPersistNewEventPayment($this->getFreshParticipant($app, $participant));

        $emails = $this->captureEmails($app, static fn () => $paymentService->confirmPayment($payment));

        self::assertCount(1, $emails);
        $this->assertCarriesEntryCode($isShown, $emails[0]);
    }

    #[DataProvider('eventTypes')]
    public function testOnlyTheRecipientOfATicketGetsTheEntryCode(string $eventType, bool $isShown): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app, $eventType);
        $sender = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $recipient = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $paymentService = $this->getService($app, PaymentService::class);
        $paymentService->confirmPayment(
            $paymentService->createAndPersistNewEventPayment($this->getFreshParticipant($app, $sender)),
        );
        $transferService = $this->getService($app, PaymentTransferService::class);

        $emails = $this->captureEmails($app, fn () => $transferService->transferPayment(
            $this->getFreshParticipant($app, $sender),
            $this->getFreshParticipant($app, $recipient),
        ));

        self::assertCount(2, $emails);
        self::assertSame($recipient->getUserButNotNull()->email, $emails[0]->getTo()[0]->getAddress());
        $this->assertCarriesEntryCode($isShown, $emails[0]);
        $this->assertCarriesEntryCode(false, $emails[1]);
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function eventTypes(): array
    {
        return [
            'event that shows it' => ['default', true],
            'event that does not' => ['korbo', false],
        ];
    }

    public function testTheMailApprovedWithoutPaymentCarriesTheEntryCode(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app, 'default');
        $this->mutateEventForTest($app->getContainer(), $event, ['defaultPrice' => 0]);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Closed);
        $participantService = $this->getService($app, ParticipantService::class);

        $emails = $this->captureEmails($app, fn () => $participantService->approveRegistration(
            $this->getFreshParticipant($app, $participant),
        ));

        self::assertCount(1, $emails);
        $this->assertCarriesEntryCode(true, $emails[0]);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function prepareEvent(App $app, string $eventType): Event
    {
        $this->setEventType($app->getContainer(), $eventType, 'test-event-slug');
        $event = $this->getService($app, EventRepository::class)->findBySlug('test-event-slug');
        self::assertInstanceOf(Event::class, $event);
        $this->initializeMailerSettings($app, $event);

        return $event;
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

    private function assertCarriesEntryCode(bool $isCarried, TemplatedEmail $email): void
    {
        $html = $email->getHtmlBody();
        self::assertIsString($html);

        self::assertSame($isCarried, str_contains($html, self::QR_IMAGE), 'image in the text');
        self::assertCount($isCarried ? 1 : 0, $email->getAttachments(), 'attached image');
    }
}
