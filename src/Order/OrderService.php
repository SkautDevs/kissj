<?php

declare(strict_types=1);

namespace kissj\Order;

use Closure;
use DateTimeInterface;
use kissj\Application\DateTimeUtils;
use kissj\BankPayment\BankPaymentRepository;
use kissj\Mailer\Mailer;
use kissj\Participant\Participant;
use kissj\Participant\Patrol\PatrolParticipant;
use kissj\Participant\TechnicalTeam\TechnicalTeamParticipant;
use kissj\Payment\Payment;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentService;
use kissj\Payment\PaymentSource;
use kissj\Payment\PaymentStatus;
use kissj\Programme\ProgrammeEnrolment;
use kissj\Telemetry\MetricName;
use kissj\Telemetry\Metrics;
use LogicException;
use Psr\Log\LoggerInterface;
use Throwable;

readonly class OrderService
{
    public function __construct(
        private ParticipantOrderRepository $participantOrderRepository,
        private ParticipantOrderLineRepository $participantOrderLineRepository,
        private PaymentRepository $paymentRepository,
        private PaymentService $paymentService,
        private BankPaymentRepository $bankPaymentRepository,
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

    public function notifyPaymentCancelled(Payment $payment, string $reason): void
    {
        $order = $this->participantOrderRepository->getOneBy(['payment' => $payment]);

        $this->sendEmail($order, fn () => $this->mailer->sendOrderPaymentCancelled($order, $reason));
    }

    public function isMoneyReceivedFor(ProgrammeEnrolment $enrolment): bool
    {
        $order = $this->participantOrderRepository->findLiveForEnrolment($enrolment);

        return $order !== null && ($this->isPaid($order) || $this->hasUnresolvedBankPayment($order));
    }

    public function releaseFor(ProgrammeEnrolment $enrolment): void
    {
        $order = $this->participantOrderRepository->findLiveForEnrolment($enrolment);
        if ($order === null) {
            return;
        }

        $this->participantOrderRepository->transactional(function () use ($order): void {
            $this->paymentService->cancelWaitingPayment($order->payment, PaymentSource::OrderReleased);
            $order->cancelledAt = DateTimeUtils::getDateTime();
            $this->participantOrderRepository->persist($order);
        });

        $this->countOrder(MetricName::OrdersReleased, $order);
        $this->logger->info('Released order', ['orderId' => $order->id]);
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
