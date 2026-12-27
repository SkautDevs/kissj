<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Authorization\RefusalException;
use kissj\Event\EventRepository;
use kissj\Mailer\Mailer;
use kissj\Order\OrderService;
use kissj\Participant\CancellationPolicy;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantService;
use kissj\Participant\Troop\TroopParticipantRepository;
use kissj\Participant\TshirtService;
use kissj\Payment\Payment;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentService;
use kissj\Payment\PaymentSource;
use kissj\Programme\ProgrammeEnrolmentService;
use kissj\Telemetry\Metrics;
use kissj\User\UserRepository;
use kissj\User\UserService;
use kissj\User\UserStatus;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class ParticipantServiceMetricsTest extends AppTestCase
{
    public function testApprovingClosedIstCountsApprovedWithRoleAndEvent(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $this->initializeMailerSettings($app, $event);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Closed);

        $this->buildService(
            $app,
            $this->expectOneCount('registrations.approved', ['role' => 'ist', 'event' => 'test-slug']),
        )
            ->approveRegistration($ist);
    }

    public function testApprovingClosedIstWithPriceCountsApprovedOnce(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $this->mutateEventForTest($app->getContainer(), $event, ['defaultPrice' => 1000]);
        $this->initializeMailerSettings($app, $event);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Closed);

        $this->buildService(
            $app,
            $this->expectOneCount('registrations.approved', ['role' => 'ist', 'event' => 'test-slug']),
        )
            ->approveRegistration($ist);

        $user = $this->getService($app, UserRepository::class)->get($ist->getUserButNotNull()->id);
        self::assertSame('approved', $user->status->value);
        self::assertCount(1, $this->getService($app, PaymentRepository::class)->findRegistrationPayments($ist));
    }

    public function testApprovingTroopParticipantCountsApprovedWithRoleTp(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $this->initializeMailerSettings($app, $event);
        $troopParticipant = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Closed);

        $this->buildService(
            $app,
            $this->expectOneCount('registrations.approved', ['role' => 'tp', 'event' => 'test-slug']),
        )
            ->approveRegistration($troopParticipant);
    }

    public function testRefusedApproveCountsNothing(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Open);
        $metrics = $this->createMock(Metrics::class);
        $metrics->expects(self::never())->method('count');

        try {
            $this->buildService($app, $metrics)->approveRegistration($ist);
            self::fail('Open participant was approved');
        } catch (RefusalException $e) {
            self::assertSame('notWaitingForApproval', $e->refusal->reason->code());
        }
    }

    public function testDenyingClosedIstCountsDeniedWithRoleAndEvent(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $this->initializeMailerSettings($app, $event);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Closed);

        $this->buildService(
            $app,
            $this->expectOneCount('registrations.denied', ['role' => 'ist', 'event' => 'test-slug']),
        )
            ->denyRegistration($ist, 'missing data');
    }

    public function testRefusedDenyCountsNothing(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Open);
        $metrics = $this->createMock(Metrics::class);
        $metrics->expects(self::never())->method('count');

        try {
            $this->buildService($app, $metrics)->denyRegistration($ist, 'missing data');
            self::fail('Open participant was denied');
        } catch (RefusalException $e) {
            self::assertSame('notWaitingForApproval', $e->refusal->reason->code());
        }
    }

    public function testEditingAfterLockCountsEditedAfterLockWithRole(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Closed);
        $ca = $event->eventType->getContentArbiterForRole($ist->getRoleOrFail());

        $this->buildService($app, $this->expectOneCount('registrations.edited_after_lock', ['role' => 'ist']))
            ->updateEditableAfterLockFields($ist, ['notes' => 'late note'], [$ca->notes]);
    }

    public function testAdminEditCountsAdminEditedAndKeepsUploadedFileFields(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Closed);
        $ist->setUploadedFile('parentalConsent', 'consent-file.pdf', 'original.pdf', 'application/pdf');
        $ca = $event->eventType->getContentArbiterForRole($ist->getRoleOrFail());

        $this->buildService($app, $this->expectOneCount('participants.admin_edited', []))
            ->changeDetailsByAdmin($ist, ['notes' => 'admin note'], [$ca->notes, $ca->parentalConsent]);

        $reloaded = $this->getService($app, ParticipantRepository::class)->getOneBy(['id' => $ist->id]);
        self::assertSame('admin note', $reloaded->notes);
        self::assertSame('consent-file.pdf', $reloaded->getUploadedFilename('parentalConsent'));
    }

    public function testChangingPriceCountsPriceChanged(): void
    {
        $app = $this->getTestApp();
        $payment = $this->createWaitingPayment($app);

        $this->buildService($app, $this->expectOneCount('payments.price_changed', []))
            ->changePaymentPrice($payment, 300, 'discount');
    }

    public function testChangingPriceOfPaidPaymentCountsNothing(): void
    {
        $app = $this->getTestApp();
        $payment = $this->createWaitingPayment($app);
        $this->getService($app, PaymentService::class)->confirmPayment($payment, PaymentSource::Unknown);
        $metrics = $this->createMock(Metrics::class);
        $metrics->expects(self::never())->method('count');

        $service = $this->buildService($app, $metrics);

        $this->assertRefusedWith('notWaiting', fn () => $service->changePaymentPrice($payment, 300, 'discount'));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createWaitingPayment(App $app): Payment
    {
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $this->mutateEventForTest($app->getContainer(), $event, ['defaultPrice' => 500]);
        $this->initializeMailerSettings($app, $event);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Closed);
        $this->getService($app, ParticipantService::class)->approveRegistration($ist);

        return $this->getService($app, PaymentRepository::class)->findRegistrationPayments($ist)[0];
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function buildService(App $app, Metrics $metrics): ParticipantService
    {
        return new ParticipantService(
            $this->getService($app, ParticipantRepository::class),
            $this->getService($app, TroopParticipantRepository::class),
            $this->getService($app, PaymentService::class),
            $this->getService($app, UserService::class),
            $this->getService($app, Mailer::class),
            $this->getService($app, OrderService::class),
            $metrics,
            $this->getService($app, TshirtService::class),
            $this->getService($app, EventRepository::class),
            $this->getService($app, UserRepository::class),
            $this->getService($app, ProgrammeEnrolmentService::class),
            $this->getService($app, PaymentRepository::class),
            new CancellationPolicy(),
        );
    }
}
