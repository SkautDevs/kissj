<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantService;
use kissj\Payment\Payment;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentStatus;
use kissj\User\UserRepository;
use kissj\User\UserStatus;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Tests\AppTestCase;

class AdminPaymentRefusalTest extends AppTestCase
{
    public function testCancellingCancelledPaymentIsRefusedWithoutMail(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $this->initializeMailerSettings($app, $event);
        $payment = $this->createPayment($app, $event, PaymentStatus::Canceled, UserStatus::Closed);

        $app = $this->loginAdminForEvent($app, $event);
        $sentTo = $this->captureSentMessageRecipients($app);
        $followed = $this->requestFollowingRedirects($this->createRequest(
            '/v2/event/' . $event->slug . '/admin/payments/cancelPayment/' . $payment->id,
            'POST',
            ['reason' => 'again'],
        ));

        $this->assertRefusedTo(
            $app,
            $followed,
            $event,
            'admin-dashboard',
            'warning',
            'flash.warning.paymentAlreadyCanceled',
        );
        self::assertSame('closed', $this->freshUserStatus($app, $payment));
        self::assertCount(0, $sentTo);
    }

    public function testConfirmingCancelledPaymentIsRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $payment = $this->createPayment($app, $event, PaymentStatus::Canceled, UserStatus::Closed);

        $app = $this->loginAdminForEvent($app, $event);
        $followed = $this->requestFollowingRedirects($this->confirmRequest($event, $payment));

        $this->assertRefusedTo(
            $app,
            $followed,
            $event,
            'admin-dashboard',
            'warning',
            'flash.warning.paymentNotWaiting',
        );
        self::assertSame('canceled', $this->freshPaymentStatus($app, $event, $payment));
    }

    public function testConfirmingPaidPaymentIsRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $payment = $this->createPayment($app, $event, PaymentStatus::Paid, UserStatus::Paid);

        $app = $this->loginAdminForEvent($app, $event);
        $followed = $this->requestFollowingRedirects($this->confirmRequest($event, $payment));

        $this->assertRefusedTo(
            $app,
            $followed,
            $event,
            'admin-dashboard',
            'warning',
            'flash.warning.paymentAlreadyPaid',
        );
        self::assertSame('paid', $this->freshPaymentStatus($app, $event, $payment));
    }

    public function testCancellingPaidPaymentIsRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $this->initializeMailerSettings($app, $event);
        $payment = $this->createPayment($app, $event, PaymentStatus::Paid, UserStatus::Paid);

        $app = $this->loginAdminForEvent($app, $event);
        $sentTo = $this->captureSentMessageRecipients($app);
        $followed = $this->requestFollowingRedirects($this->createRequest(
            '/v2/event/' . $event->slug . '/admin/payments/cancelPayment/' . $payment->id,
            'POST',
            ['reason' => 'too late'],
        ));

        $this->assertRefusedTo(
            $app,
            $followed,
            $event,
            'admin-dashboard',
            'warning',
            'flash.warning.paymentNotWaiting',
        );
        self::assertSame('paid', $this->freshPaymentStatus($app, $event, $payment));
        self::assertCount(0, $sentTo);
    }

    public function testChangingPriceOfPaidPaymentIsRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $payment = $this->createPayment($app, $event, PaymentStatus::Paid, UserStatus::Paid);
        $participant = $payment->participant;
        self::assertInstanceOf(Participant::class, $participant);
        $paymentRepository = $this->getService($app, PaymentRepository::class);
        $paymentsBefore = count($paymentRepository->findRegistrationPayments($participant));

        $this->assertRefusedWith(
            'notWaiting',
            fn () => $this->getService($app, ParticipantService::class)->changePaymentPrice($payment, 500, 'late'),
        );

        self::assertSame('paid', $this->freshPaymentStatus($app, $event, $payment));
        self::assertCount($paymentsBefore, $paymentRepository->findRegistrationPayments($participant));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createPayment(App $app, Event $event, PaymentStatus $status, UserStatus $userStatus): Payment
    {
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, $userStatus);

        return $this->createFinancesPayment($app, $event, $status, '450', participant: $participant);
    }

    private function confirmRequest(Event $event, Payment $payment): ServerRequestInterface
    {
        return $this->createRequest(
            '/v2/event/' . $event->slug . '/admin/payments/confirmPayment/' . $payment->id,
            'POST',
            [],
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function freshPaymentStatus(App $app, Event $event, Payment $payment): string
    {
        return $this->getService($app, PaymentRepository::class)->getById($payment->id, $event)->status->value;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function freshUserStatus(App $app, Payment $payment): string
    {
        $participant = $payment->participant;
        self::assertInstanceOf(Participant::class, $participant);

        return $this->getService($app, UserRepository::class)->get(
            $participant->getUserButNotNull()->id,
        )->status->value;
    }
}
