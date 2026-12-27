<?php

declare(strict_types=1);

namespace kissj\Payment;

use Dibi\Row;
use kissj\Event\Event;
use kissj\Orm\EntityNotFoundException;
use kissj\Orm\Repository;
use kissj\Participant\Participant;
use LeanMapper\Fluent;

/**
 * @method Payment|null findWithLock(int $paymentId)
 */
class PaymentRepository extends Repository
{
    public function getById(int $paymentId, Event $event): Payment
    {
        $qb = $this->createFluent();
        $qb->join('participant')->as('participant')->on('participant.id = payment.participant_id');
        $qb->join('user')->as('u')->on('u.id = participant.user_id');
        $qb->where('u.event_id = %i', $event->id);
        $qb->where('payment.id = %i', $paymentId);

        /** @var ?(Row&iterable<string, mixed>) $row */
        $row = $qb->fetch();
        if ($row === null) {
            throw new EntityNotFoundException(sprintf('Payment with ID %s not found', $paymentId));
        }

        /** @var Payment $payment */
        $payment = $this->createEntity($row);

        return $payment;
    }

    public function claimStatusChange(Payment $payment, PaymentStatus $expectedStatus, PaymentStatus $newStatus): bool
    {
        $this->connection->update($this->getTable(), ['status' => $newStatus->value])
            ->where('id = %i', $payment->id)
            ->and('status = %s', $expectedStatus->value)
            ->execute();

        if ($this->connection->getAffectedRows() !== 1) {
            return false;
        }

        $payment->status = $newStatus;

        return true;
    }

    public function isVariableNumberExisting(string $variableNumber): bool
    {
        return $this->isExisting(['variable_symbol' => $variableNumber]);
    }

    /**
     * @return Payment[]
     */
    public function getWaitingPaymentsKeydByVariableSymbols(Event $event): array
    {
        $waitingEventPayments = $this->getEventPayments($event);

        $finalPayments = [];
        foreach ($waitingEventPayments as $payment) {
            if (array_key_exists($payment->variableSymbol, $finalPayments)) {
                throw new \RuntimeException(
                    'More payments with same variable symbol existing: ' . $payment->variableSymbol,
                );
            }
            $finalPayments[$payment->variableSymbol] = $payment;
        }

        return $finalPayments;
    }

    /**
     * @return Payment[]
     */
    public function getDuePayments(Event $event): array
    {
        $waitingEventPayments = $this->getEventPayments($event);

        return array_filter(
            $waitingEventPayments,
            fn (Payment $payment) => $payment->isForOrder() === false && $payment->isPaymentOverdue(),
        );
    }

    /**
     * @return Payment[]
     */
    public function findRegistrationPayments(Participant $participant): array
    {
        /** @var Payment[] $payments */
        $payments = $this->findBy(['participant' => $participant, 'kind' => PaymentKind::Registration->value]);

        return $payments;
    }

    public function countWaitingPayments(Participant $participant): int
    {
        return $this->countRegistrationPayments($participant, PaymentStatus::Waiting);
    }

    public function countPaidPayments(Participant $participant): int
    {
        return $this->countRegistrationPayments($participant, PaymentStatus::Paid);
    }

    private function countRegistrationPayments(Participant $participant, PaymentStatus $status): int
    {
        return $this->countBy([
            'participant' => $participant,
            'kind' => PaymentKind::Registration->value,
            'status' => $status->value,
        ]);
    }

    /**
     * @return Payment[]
     */
    public function getNotCanceledEventPayments(Event $event): array
    {
        $qb = $this->createEventPaymentsFluent($event);
        $qb->where('payment.kind = %s', PaymentKind::Registration);
        $qb->where('payment.status != %s', PaymentStatus::Canceled);

        /** @var list<Row> $rows */
        $rows = $qb->fetchAll();
        /** @var Payment[] $payments */
        $payments = $this->createEntities($rows);

        return $payments;
    }

    /**
     * @return Payment[]
     */
    private function getEventPayments(Event $event): array
    {
        $qb = $this->createEventPaymentsFluent($event);
        $qb->where('payment.status = %s', PaymentStatus::Waiting);

        /** @var list<Row> $rows */
        $rows = $qb->fetchAll();
        /** @var Payment[] $waitingEventPayments */
        $waitingEventPayments = $this->createEntities($rows);

        return $waitingEventPayments;
    }

    private function createEventPaymentsFluent(Event $event): Fluent
    {
        $qb = $this->createFluent();
        $qb->join('participant')->as('participant')->on('participant.id = payment.participant_id');
        $qb->join('user')->as('u')->on('u.id = participant.user_id');
        $qb->where('u.event_id = %i', $event->id);

        return $qb;
    }
}
