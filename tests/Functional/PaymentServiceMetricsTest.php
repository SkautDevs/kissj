<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\BankPayment\BankPaymentRepository;
use kissj\BankPayment\BankServiceProvider;
use kissj\Event\EventRepository;
use kissj\Mailer\Mailer;
use kissj\Orm\EntityNotFoundException;
use kissj\Participant\ParticipantRepository;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentService;
use kissj\Telemetry\Metrics;
use kissj\User\UserService;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Slim\App;
use Tests\AppTestCase;

class PaymentServiceMetricsTest extends AppTestCase
{
    public function testMarkingPairedCountsMarkedPaired(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $bankPayment = $this->createBankPayment($this->getService($app, BankPaymentRepository::class), $event);

        $this->buildService($app, $this->expectOneCount('payments.marked_paired'))
            ->setBankPaymentPaired($bankPayment->id, $event);
    }

    public function testMarkingUnrelatedCountsMarkedUnrelated(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $bankPayment = $this->createBankPayment($this->getService($app, BankPaymentRepository::class), $event);

        $this->buildService($app, $this->expectOneCount('payments.marked_unrelated'))
            ->setBankPaymentUnrelated($bankPayment->id, $event);
    }

    public function testMarkingPaymentOfOtherEventCountsNothing(): void
    {
        $app = $this->getTestApp();
        $eventRepository = $this->getService($app, EventRepository::class);
        $event = $this->getSmallTestEvent($eventRepository);
        $otherEvent = $this->getTestSlugEvent($eventRepository);
        $bankPayment = $this->createBankPayment($this->getService($app, BankPaymentRepository::class), $otherEvent);
        $metrics = $this->createMock(Metrics::class);
        $metrics->expects(self::never())->method('count');

        $this->expectException(EntityNotFoundException::class);
        $this->buildService($app, $metrics)->setBankPaymentPaired($bankPayment->id, $event);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function buildService(App $app, Metrics $metrics): PaymentService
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
}
