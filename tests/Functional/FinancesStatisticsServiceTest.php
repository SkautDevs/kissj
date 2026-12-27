<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Order\OrderLineData;
use kissj\Order\OrderService;
use kissj\Order\ParticipantOrder;
use kissj\Order\ParticipantOrderRepository;
use kissj\Order\Price;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantService;
use kissj\Payment\FinancesReport;
use kissj\Payment\FinancesStatisticsService;
use kissj\Payment\FinanceTier;
use kissj\Payment\FinanceTierStat;
use kissj\Payment\FinanceTierUnknown;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentService;
use kissj\Payment\PaymentStatus;
use kissj\Payment\ScarfFinanceTier;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class FinancesStatisticsServiceTest extends AppTestCase
{
    public function testMonthlySumsWaitingTotalAndUnknownBucketForPlainEvent(): void
    {
        $app = $this->getTestApp();
        $service = $this->getService($app, FinancesStatisticsService::class);

        $event = $this->getObrokTestEvent($app);

        $this->createFinancesPayment($app, $event, PaymentStatus::Paid, '450', '2026-05-10');
        $this->createFinancesPayment($app, $event, PaymentStatus::Paid, '600', '2026-05-20');
        $this->createFinancesPayment($app, $event, PaymentStatus::Paid, '600', '2026-06-01');
        $this->createFinancesPayment($app, $event, PaymentStatus::Paid, '450');
        $this->createFinancesPayment($app, $event, PaymentStatus::Waiting, '750');
        $this->createFinancesPayment($app, $event, PaymentStatus::Waiting, '600');
        $this->createFinancesPayment($app, $event, PaymentStatus::Canceled, '999');

        $report = $service->createFinancesReport($event);

        self::assertInstanceOf(FinancesReport::class, $report);
        self::assertSame(
            ['2026-06', '2026-05', FinancesStatisticsService::MONTH_UNKNOWN],
            array_keys($report->months),
        );
        self::assertSame(['CZK' => 1050.0], $report->months['2026-05']->sums);
        self::assertSame(['CZK' => 600.0], $report->months['2026-06']->sums);
        self::assertSame(['CZK' => 450.0], $report->months[FinancesStatisticsService::MONTH_UNKNOWN]->sums);
        self::assertSame(['CZK' => 2100.0], $report->paidTotal);
        self::assertSame(['CZK' => 1350.0], $report->waitingTotal);
        self::assertSame(4, $report->paidCount);
        self::assertSame(2, $report->waitingCount);
        self::assertFalse($report->showScarves);
        self::assertSame([], $report->tiers);
        self::assertSame(['CZK'], $report->paidCurrencies);
        self::assertSame(['CZK'], $report->waitingCurrencies);
    }

    public function testCurrenciesAreGroupedSeparatelyForPaidAndWaiting(): void
    {
        $app = $this->getTestApp();
        $service = $this->getService($app, FinancesStatisticsService::class);

        $event = $this->getObrokTestEvent($app);

        $this->createFinancesPayment($app, $event, PaymentStatus::Paid, '450', '2026-05-10', 'Kč');
        $this->createFinancesPayment($app, $event, PaymentStatus::Paid, '20', '2026-05-11', '€');
        $this->createFinancesPayment($app, $event, PaymentStatus::Waiting, '30', null, '€');

        $report = $service->createFinancesReport($event);

        self::assertSame(['CZK', 'EUR'], $report->paidCurrencies);
        self::assertSame(['EUR'], $report->waitingCurrencies);
        self::assertSame(450.0, $report->months['2026-05']->sums['CZK']);
        self::assertSame(20.0, $report->months['2026-05']->sums['EUR']);
    }

    public function testKorboScarvesAndTiers(): void
    {
        $app = $this->getTestApp();
        $service = $this->getService($app, FinancesStatisticsService::class);
        $eventRepository = $this->getService($app, EventRepository::class);

        $this->setEventType($app->getContainer(), 'korbo', 'korbo-finances');
        $event = $eventRepository->findBySlug('korbo-finances');
        self::assertNotNull($event);
        $event->defaultPrice = 450;
        $eventRepository->persist($event);
        $event = $eventRepository->get($event->id);

        $this->createFinancesPayment($app, $event, PaymentStatus::Paid, '450', '2026-05-10');
        $this->createFinancesPayment(
            $app,
            $event,
            PaymentStatus::Paid,
            '600',
            '2026-05-12',
            'Kč',
            Participant::SCARF_YES,
        );
        $this->createFinancesPayment($app, $event, PaymentStatus::Paid, '600', '2026-06-01');
        $this->createFinancesPayment(
            $app,
            $event,
            PaymentStatus::Paid,
            '750',
            '2026-06-02',
            'Kč',
            Participant::SCARF_YES,
        );
        $this->createFinancesPayment(
            $app,
            $event,
            PaymentStatus::Paid,
            '500',
            '2026-06-03',
            'Kč',
            Participant::SCARF_YES,
        );
        $this->createFinancesPayment($app, $event, PaymentStatus::Waiting, '600', null, 'Kč', Participant::SCARF_YES);

        $report = $service->createFinancesReport($event);

        self::assertTrue($report->showScarves);
        self::assertSame(1, $report->months['2026-05']->scarves);
        self::assertSame(2, $report->months['2026-06']->scarves);
        self::assertSame(3, $report->paidScarves);
        self::assertSame(1, $report->waitingScarves);
        self::assertSame([
            ['price' => 450, 'scarf' => false, 'paidCount' => 1, 'waitingCount' => 0],
            ['price' => 600, 'scarf' => false, 'paidCount' => 1, 'waitingCount' => 0],
            ['price' => 600, 'scarf' => true, 'paidCount' => 1, 'waitingCount' => 1],
            ['price' => 750, 'scarf' => true, 'paidCount' => 1, 'waitingCount' => 0],
            ['price' => null, 'scarf' => null, 'paidCount' => 1, 'waitingCount' => 0],
        ], array_map(
            static fn (FinanceTierStat $stat): array => [
                'price' => $stat->tier instanceof FinanceTier ? $stat->tier->price : null,
                'scarf' => $stat->tier instanceof ScarfFinanceTier ? $stat->tier->scarf : null,
                'paidCount' => $stat->paidCount,
                'waitingCount' => $stat->waitingCount,
            ],
            $report->tiers,
        ));
    }

    public function testKorboTiersOmitOtherRowWhenNoOffTierPayments(): void
    {
        $app = $this->getTestApp();
        $service = $this->getService($app, FinancesStatisticsService::class);
        $eventRepository = $this->getService($app, EventRepository::class);

        $this->setEventType($app->getContainer(), 'korbo', 'korbo-finances-no-other');
        $event = $eventRepository->findBySlug('korbo-finances-no-other');
        self::assertNotNull($event);
        $event->defaultPrice = 450;
        $eventRepository->persist($event);
        $event = $eventRepository->get($event->id);

        $this->createFinancesPayment($app, $event, PaymentStatus::Paid, '450', '2026-05-10');
        $this->createFinancesPayment(
            $app,
            $event,
            PaymentStatus::Paid,
            '600',
            '2026-05-12',
            'Kč',
            Participant::SCARF_YES,
        );

        $report = $service->createFinancesReport($event);

        self::assertCount(4, $report->tiers);
        foreach ($report->tiers as $stat) {
            self::assertNotInstanceOf(FinanceTierUnknown::class, $stat->tier);
        }
    }

    public function testOrdersAreCountedApartFromRegistrationPayments(): void
    {
        $app = $this->getTestApp();
        $service = $this->getService($app, FinancesStatisticsService::class);
        $event = $this->getNavigamusTestEvent($app);
        $this->initializeMailerSettings($app, $event);
        $this->createFinancesPayment($app, $event, PaymentStatus::Paid, '450', '2026-05-10');
        $this->createFinancesPayment($app, $event, PaymentStatus::Waiting, '750');
        $before = $service->createFinancesReport($event);
        self::assertSame(['CZK' => 450.0], $before->paidTotal);
        self::assertSame(['CZK' => 750.0], $before->waitingTotal);
        self::assertSame(0, $before->orders->paidCount);
        self::assertSame(0, $before->orders->waitingCount);
        self::assertSame([], $before->orders->paidTotal);
        self::assertSame([], $before->orders->waitingTotal);

        $paymentService = $this->getService($app, PaymentService::class);
        $orderService = $this->getService($app, OrderService::class);
        $this->placeOrder($app, $event, 700);
        $orderService->expireDue($event, DateTimeUtils::getDateTime('2099-01-01'));
        $this->getService($app, ParticipantService::class)
            ->cancelPayment($this->placeOrder($app, $event, 600)->payment, 'reason');
        $cancelled = $this->placeOrder($app, $event, 500);
        $this->markCancelled($app, $cancelled);
        $this->getService($app, ParticipantService::class)->cancelPayment($cancelled->payment, 'reason');
        $refunded = $this->placeOrder($app, $event, 400);
        $paymentService->confirmPayment($refunded->payment);
        $orderService->markRefunded($this->markCancelled($app, $refunded));
        $toRefund = $this->placeOrder($app, $event, 200);
        $paymentService->confirmPayment($toRefund->payment);
        $this->markCancelled($app, $toRefund);
        $paymentService->confirmPayment($this->placeOrder($app, $event, 300)->payment);
        $this->placeOrder($app, $event, 100);
        $this->placeOrder($app, $this->getTypedTestEvent($app, 'navigamus', 'other-navigamus'), 900);
        self::assertSame(
            ['waiting', 'paid', 'toRefund', 'refunded', 'cancelled', 'waived', 'expired'],
            array_map(
                static fn (ParticipantOrder $order): string => $order->getStatus()->value,
                $this->ordersOf($app, $event),
            ),
        );

        $after = $service->createFinancesReport($event);

        self::assertSame(2, $after->orders->paidCount);
        self::assertSame(['CZK' => 500.0], $after->orders->paidTotal);
        self::assertSame(1, $after->orders->waitingCount);
        self::assertSame(['CZK' => 100.0], $after->orders->waitingTotal);
        self::assertEquals($this->registrationNumbers($before), $this->registrationNumbers($after));
    }

    public function testOrdersAreSummedPerCurrency(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $paymentService = $this->getService($app, PaymentService::class);
        $paidInEuro = $this->placeOrder($app, $event, 20)->payment;
        $paidInEuro->currency = '€';
        $this->getService($app, PaymentRepository::class)->persist($paidInEuro);
        $paymentService->confirmPayment($paidInEuro);
        $paymentService->confirmPayment($this->placeOrder($app, $event, 300)->payment);
        $this->placeOrder($app, $event, 100);

        $orders = $this->getService($app, FinancesStatisticsService::class)->createFinancesReport($event)->orders;

        self::assertEquals(['CZK' => 300.0, 'EUR' => 20.0], $orders->paidTotal);
        self::assertSame(['CZK' => 100.0], $orders->waitingTotal);
        self::assertSame(['CZK', 'EUR'], $orders->getCurrencies());
    }

    /**
     * @return array<mixed>
     */
    private function registrationNumbers(FinancesReport $report): array
    {
        return array_diff_key(get_object_vars($report), ['orders' => null]);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function placeOrder(App $app, Event $event, int $price): ParticipantOrder
    {
        return $this->getService($app, OrderService::class)->place(
            $this->createPaidIstOnEvent($app, $event, 'buyer'),
            [new OrderLineData('Lezení', new Price($price, 0, 0), null)],
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function markCancelled(App $app, ParticipantOrder $order): ParticipantOrder
    {
        $order->cancelledAt = DateTimeUtils::getDateTime();
        $this->getService($app, ParticipantOrderRepository::class)->persist($order);

        return $order;
    }
}
