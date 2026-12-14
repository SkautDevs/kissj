<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Authorization\RefusalException;
use kissj\Event\EventRepository;
use kissj\Mailer\Mailer;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantService;
use kissj\Participant\Troop\TroopParticipantRepository;
use kissj\Participant\TshirtService;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentService;
use kissj\Programme\ProgrammeEnrolmentService;
use kissj\Telemetry\MetricName;
use kissj\Telemetry\Metrics;
use kissj\User\UserRepository;
use kissj\User\UserService;
use kissj\User\UserStatus;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class ParticipantRegistrationMetricsTest extends AppTestCase
{
    public function testApprovingClosedIstCountsApprovedWithRoleAndEvent(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $this->initializeMailerSettings($app, $event);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Closed);

        $this->buildService($app, $this->expectOneCount('registrations.approved', 'ist', 'test-slug'))
            ->approveRegistration($ist);
    }

    public function testApprovingClosedIstWithPriceCountsApprovedOnce(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $this->mutateEventForTest($app->getContainer(), $event, ['defaultPrice' => 1000]);
        $this->initializeMailerSettings($app, $event);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Closed);

        $this->buildService($app, $this->expectOneCount('registrations.approved', 'ist', 'test-slug'))
            ->approveRegistration($ist);

        $user = $this->getService($app, UserRepository::class)->get($ist->getUserButNotNull()->id);
        self::assertSame('approved', $user->status->value);
        self::assertCount(1, $this->getService($app, PaymentRepository::class)->findByParticipant($ist));
    }

    public function testApprovingTroopParticipantCountsApprovedWithRoleTp(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $this->initializeMailerSettings($app, $event);
        $troopParticipant = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Closed);

        $this->buildService($app, $this->expectOneCount('registrations.approved', 'tp', 'test-slug'))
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

        $this->buildService($app, $this->expectOneCount('registrations.denied', 'ist', 'test-slug'))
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

    private function expectOneCount(string $name, string $role, string $event): Metrics
    {
        $metrics = $this->createMock(Metrics::class);
        $metrics->expects(self::once())
            ->method('count')
            ->willReturnCallback(
                static function (MetricName $metricName, int $value, array $attributes) use (
                    $name,
                    $role,
                    $event,
                ): void {
                    self::assertSame($name, $metricName->value);
                    self::assertSame(1, $value);
                    self::assertSame(['role' => $role, 'event' => $event], $attributes);
                },
            );

        return $metrics;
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
            $metrics,
            $this->getService($app, TshirtService::class),
            $this->getService($app, EventRepository::class),
            $this->getService($app, UserRepository::class),
            $this->getService($app, ProgrammeEnrolmentService::class),
            $this->getService($app, PaymentRepository::class),
        );
    }
}
