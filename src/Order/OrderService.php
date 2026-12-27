<?php

declare(strict_types=1);

namespace kissj\Order;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use kissj\Application\DateTimeUtils;
use kissj\Authorization\RefusalException;
use kissj\BankPayment\BankPaymentRepository;
use kissj\Event\Event;
use kissj\Mailer\Mailer;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\Patrol\PatrolParticipant;
use kissj\Participant\TechnicalTeam\TechnicalTeamParticipant;
use kissj\Payment\Payment;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentService;
use kissj\Payment\PaymentSource;
use kissj\Payment\PaymentStatus;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeEnrolment;
use kissj\Programme\ProgrammeEnrolmentRepository;
use kissj\Programme\ProgrammeRepository;
use kissj\Telemetry\MetricName;
use kissj\Telemetry\Metrics;
use LogicException;
use Psr\Log\LoggerInterface;
use Throwable;

readonly class OrderService
{
    private const int EXPIRY_GRACE_DAYS = 1;

    public function __construct(
        private ParticipantOrderRepository $participantOrderRepository,
        private ParticipantOrderLineRepository $participantOrderLineRepository,
        private PaymentRepository $paymentRepository,
        private PaymentService $paymentService,
        private BankPaymentRepository $bankPaymentRepository,
        private ParticipantRepository $participantRepository,
        private ProgrammeRepository $programmeRepository,
        private ProgrammeEnrolmentRepository $programmeEnrolmentRepository,
        private Mailer $mailer,
        private Metrics $metrics,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param list<OrderLineData> $lines
     */
    public function place(Participant $participant, array $lines): ParticipantOrder
    {
        $total = array_sum(array_map(static fn (OrderLineData $line): int => $line->price->getTotal(), $lines));
        if ($total === 0) {
            throw new LogicException('An order for nothing cannot be placed');
        }

        $payer = $this->getPayer($participant);
        $order = $this->participantOrderRepository->transactional(
            function () use ($payer, $lines, $total): ParticipantOrder {
                $event = $payer->getUserButNotNull()->event;
                $payment = $this->paymentService->createAndPersistNewOrderPayment(
                    $payer,
                    $total,
                    implode(', ', array_map(static fn (OrderLineData $line): string => $line->name, $lines)),
                    $event->eventType->calculateOrderDueDate(
                        DateTimeUtils::getDateTime(),
                        $this->findEarliestProgrammeStart($lines),
                        $event->endDay,
                    ),
                );
                $order = $this->participantOrderRepository->create($payer, $payment);
                foreach ($lines as $line) {
                    $this->participantOrderLineRepository->create($order, $line);
                }

                return $order;
            },
        );

        $this->countOrder(MetricName::OrdersPlaced, $order);
        $this->logger->info('Placed order', ['orderId' => $order->id, 'participantId' => $payer->id]);

        return $order;
    }

    public function notifyPlaced(ParticipantOrder $order): void
    {
        $this->sendEmail($order, fn () => $this->mailer->sendOrderPlaced($order));
    }

    /**
     * @param list<ReleasedOrder> $releasedOrders
     */
    public function notifyReleased(array $releasedOrders, OrderReleaseCause $cause): void
    {
        foreach ($releasedOrders as $releasedOrder) {
            $this->sendEmail(
                $releasedOrder->order,
                fn () => $this->mailer->sendOrderReleased($releasedOrder, $cause),
            );
        }
    }

    public function notifyPaymentCancelled(Payment $payment, string $reason): void
    {
        $order = $this->participantOrderRepository->getOneBy(['payment' => $payment]);

        $this->sendEmail($order, fn () => $this->mailer->sendOrderPaymentCancelled($order, $reason));
    }

    public function isPaidFor(ProgrammeEnrolment $enrolment): bool
    {
        $order = $this->participantOrderRepository->findLiveForEnrolment($enrolment);

        return $order !== null && $this->isPaid($order);
    }

    public function isMoneyReceivedFor(ProgrammeEnrolment $enrolment): bool
    {
        $order = $this->participantOrderRepository->findLiveForEnrolment($enrolment);

        return $order !== null && ($this->isPaid($order) || $this->hasUnresolvedBankPayment($order));
    }

    /**
     * @param list<ProgrammeEnrolment> $enrolments
     * @return list<ReleasedOrder>
     */
    public function releaseAll(array $enrolments): array
    {
        $ordersByEnrolment = $this->participantOrderRepository->findLiveByEnrolmentIds(
            array_map(static fn (ProgrammeEnrolment $enrolment): int => $enrolment->id, $enrolments),
        );

        $orders = [];
        foreach ($ordersByEnrolment as $order) {
            $orders[$order->id] = $order;
        }

        return array_values(array_filter(
            array_map($this->release(...), $orders),
            static fn (?ReleasedOrder $releasedOrder): bool => $releasedOrder !== null,
        ));
    }

    public function moveTo(ProgrammeEnrolment $from, ProgrammeEnrolment $to): void
    {
        $order = $this->participantOrderRepository->findLiveForEnrolment($from)
            ?? throw new LogicException('An enrolment without a live order has nothing to move');
        $payer = $this->getPayer($to->participant);

        $this->participantOrderRepository->transactional(function () use ($order, $from, $to, $payer): void {
            foreach ($order->lines as $line) {
                if ($line->programmeEnrolment?->id === $from->id) {
                    $line->programmeEnrolment = $to;
                    $this->participantOrderLineRepository->persist($line);
                }
            }
            $order->payment->participant = $payer;
            $this->paymentRepository->persist($order->payment);
            $order->participant = $payer;
            $this->participantOrderRepository->persist($order);
        });

        $this->logger->info('Moved order', ['orderId' => $order->id, 'participantId' => $payer->id]);
    }

    public function expireDue(Event $event, DateTimeImmutable $now): int
    {
        $dueBefore = $now->setTimezone(new DateTimeZone(DateTimeUtils::TIMEZONE))
            ->setTime(0, 0)
            ->modify(sprintf('-%d days', self::EXPIRY_GRACE_DAYS));

        $expiredCount = 0;
        foreach ($this->participantOrderRepository->findLiveWaitingDueBefore($event, $dueBefore) as $order) {
            try {
                if ($this->expire($order, $now) === false) {
                    continue;
                }

                $expiredCount++;
            } catch (Throwable $e) {
                $this->logger->error('Failed to expire an order', ['orderId' => $order->id, 'exception' => $e]);

                continue;
            }

            $this->sendEmail($order, fn () => $this->mailer->sendOrderExpired($order));
        }

        return $expiredCount;
    }

    public function markRefunded(ParticipantOrder $order): void
    {
        $this->participantOrderRepository->transactional(function () use ($order): void {
            $lockedOrder = $this->participantOrderRepository->findWithLock($order->id);
            if ($lockedOrder?->getStatus() !== OrderStatus::ToRefund) {
                throw new RefusalException(OrderRefusal::NotToRefund);
            }

            $lockedOrder->refundedAt = DateTimeUtils::getDateTime();
            $this->participantOrderRepository->persist($lockedOrder);
        });

        $this->countOrder(MetricName::OrdersRefunded, $order);
        $this->logger->info('Marked order as refunded', ['orderId' => $order->id]);
    }

    private function release(ParticipantOrder $order): ?ReleasedOrder
    {
        $releasedOrder = $this->participantOrderRepository->transactional(
            function () use ($order): ?ReleasedOrder {
                $paymentStatus = $this->paymentRepository->findWithLock($order->payment->id)->status
                    ?? throw new LogicException('An order without a payment cannot be released');
                if ($this->participantOrderRepository->findWithLock($order->id)?->isLive() !== true) {
                    return null;
                }

                $this->paymentService->cancelWaitingPayment($order->payment, PaymentSource::OrderReleased);
                $order->cancelledAt = DateTimeUtils::getDateTime();
                $this->participantOrderRepository->persist($order);

                return new ReleasedOrder($order, OrderStatus::derive($paymentStatus, null, null, null));
            },
        );
        if ($releasedOrder === null) {
            return null;
        }

        $this->countOrder(MetricName::OrdersReleased, $order);
        $this->logger->info('Released order', ['orderId' => $order->id]);

        return $releasedOrder;
    }

    private function isPaid(ParticipantOrder $order): bool
    {
        return $this->paymentRepository->findWithLock($order->payment->id)?->status === PaymentStatus::Paid;
    }

    private function hasUnresolvedBankPayment(ParticipantOrder $order): bool
    {
        return $this->bankPaymentRepository->hasUnresolvedWithVariableSymbol(
            $order->participant->getUserButNotNull()->event,
            $order->payment->variableSymbol,
        );
    }

    /**
     * @param Closure(): void $send
     */
    private function sendEmail(ParticipantOrder $order, Closure $send): void
    {
        try {
            $send();
        } catch (Throwable $e) {
            $this->logger->error(
                'Failed to send an email about an order',
                ['orderId' => $order->id, 'exception' => $e],
            );
        }
    }

    private function expire(ParticipantOrder $order, DateTimeImmutable $now): bool
    {
        $isExpired = $this->participantOrderRepository->transactional(function () use ($order, $now): bool {
            $enrolments = $this->getEnrolments($order);
            $this->participantRepository->lock($order->participant);
            $programmes = $this->programmeRepository->findWithLockInIdOrder(array_map(
                static fn (ProgrammeEnrolment $enrolment): int => $enrolment->programme->id,
                $enrolments,
            ));

            if (
                array_any(
                    $programmes,
                    static fn (?Programme $programme): bool => $programme?->hasStarted($now) === true,
                )
                || $this->hasUnresolvedBankPayment($order)
                || $this->paymentService->cancelWaitingPayment($order->payment, PaymentSource::OrderExpired) === false
            ) {
                return false;
            }

            foreach ($enrolments as $enrolment) {
                $this->programmeEnrolmentRepository->softDelete($enrolment, $now);
            }
            $order->expiredAt = $now;
            $this->participantOrderRepository->persist($order);

            return true;
        });
        if ($isExpired === false) {
            return false;
        }

        $this->countOrder(MetricName::OrdersExpired, $order);
        $this->logger->info('Expired order', ['orderId' => $order->id]);

        return true;
    }

    /**
     * @return list<ProgrammeEnrolment>
     */
    private function getEnrolments(ParticipantOrder $order): array
    {
        return array_values(array_filter(
            array_map(
                static fn (ParticipantOrderLine $line): ?ProgrammeEnrolment => $line->programmeEnrolment,
                $order->lines,
            ),
            static fn (?ProgrammeEnrolment $enrolment): bool => $enrolment !== null,
        ));
    }

    private function getPayer(Participant $participant): Participant
    {
        return match (true) {
            $participant instanceof PatrolParticipant => $participant->patrolLeader,
            $participant instanceof TechnicalTeamParticipant => $participant->technicalTeamLeader,
            default => $participant,
        };
    }

    /**
     * @param list<OrderLineData> $lines
     */
    private function findEarliestProgrammeStart(array $lines): ?DateTimeInterface
    {
        $starts = array_filter(
            array_map(
                static fn (OrderLineData $line): ?DateTimeInterface => $line->enrolment?->programme->start,
                $lines,
            ),
            static fn (?DateTimeInterface $start): bool => $start !== null,
        );

        return $starts === [] ? null : min($starts);
    }

    private function countOrder(MetricName $metricName, ParticipantOrder $order): void
    {
        $this->metrics->count(
            $metricName,
            1,
            ['event' => $order->participant->getUserButNotNull()->event->slug],
        );
    }
}
