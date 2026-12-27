<?php

declare(strict_types=1);

namespace kissj\Order;

use DateTimeInterface;
use Dibi\Row;
use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Orm\EntityNotFoundException;
use kissj\Orm\Order;
use kissj\Orm\Repository;
use kissj\Participant\Participant;
use kissj\Payment\Payment;
use kissj\Payment\PaymentStatus;
use kissj\Programme\ProgrammeEnrolment;
use LeanMapper\Fluent;

/**
 * @table participant_order
 *
 * @method ParticipantOrder get(int $orderId)
 * @method ParticipantOrder getOneBy(mixed[] $criteria)
 * @method ParticipantOrder[] findBy(mixed[] $criteria, Order[] $orders = [])
 * @method ParticipantOrder|null findOneBy(mixed[] $criteria, Order[] $orders = [])
 * @method ParticipantOrder|null findWithLock(int $orderId)
 */
class ParticipantOrderRepository extends Repository
{
    public function getById(int $orderId, Event $event): ParticipantOrder
    {
        $qb = $this->createEventFluent($event);
        $qb->where('participant_order.id = %i', $orderId);

        return $this->fetchOrders($qb)[0]
            ?? throw new EntityNotFoundException('Order not found for event');
    }

    /**
     * @return list<ParticipantOrder>
     */
    public function findForEvent(Event $event): array
    {
        $qb = $this->createEventFluent($event);
        $qb->orderBy('participant_order.id')->desc();

        return $this->fetchOrders($qb);
    }

    public function countToRefund(Event $event): int
    {
        $qb = $this->createEventFluent($event)->removeClause('select')->select('count(*)');
        $qb->join('payment')->as('payment')->on('payment.id = participant_order.payment_id');
        $qb->where('participant_order.cancelled_at IS NOT NULL');
        $qb->where('participant_order.expired_at IS NULL');
        $qb->where('participant_order.refunded_at IS NULL');
        $qb->where('payment.status = %s', PaymentStatus::Paid->value);

        /** @var int $count */
        $count = $qb->fetchSingle();

        return $count;
    }

    /**
     * @return array<int, int> programme id => number of live paid orders, only programmes that have one
     */
    public function countPaidByProgramme(Event $event): array
    {
        $qb = $this->createEventFluent($event)->removeClause('select')
            ->select('programme_enrolment.programme_id, count(DISTINCT participant_order.id) AS order_count');
        $this->addLiveConditions($qb);
        $qb->join('payment')->as('payment')->on('payment.id = participant_order.payment_id');
        $qb->join('participant_order_line')->as('line')->on('line.participant_order_id = participant_order.id');
        $qb->join('programme_enrolment')->as('programme_enrolment')
            ->on('programme_enrolment.id = line.programme_enrolment_id');
        $qb->where('payment.status = %s', PaymentStatus::Paid->value);
        $qb->groupBy('programme_enrolment.programme_id');

        /** @var array<int, int> $counts */
        $counts = $qb->fetchPairs('programme_id', 'order_count');

        return $counts;
    }

    public function findLiveForEnrolment(ProgrammeEnrolment $enrolment): ?ParticipantOrder
    {
        return $this->findLiveByEnrolmentIds([$enrolment->id])[$enrolment->id] ?? null;
    }

    /**
     * @return list<ParticipantOrder> orders of enrolments the participant has not renewed, newest first
     */
    public function findExpiredForParticipant(Participant $participant): array
    {
        $qb = $this->createFluent();
        $qb->where('participant_order.expired_at IS NOT NULL');
        $qb->where(
            'participant_order.id IN ('
            . 'SELECT participant_order_line.participant_order_id FROM participant_order_line'
            . ' JOIN programme_enrolment ON programme_enrolment.id = participant_order_line.programme_enrolment_id'
            . ' WHERE programme_enrolment.participant_id = %i'
            . ' AND NOT EXISTS (SELECT 1 FROM programme_enrolment newer'
            . ' WHERE newer.participant_id = programme_enrolment.participant_id'
            . ' AND newer.programme_id = programme_enrolment.programme_id'
            . ' AND newer.id > programme_enrolment.id))',
            $participant->id,
        );
        $qb->orderBy('participant_order.id')->desc();

        return $this->fetchOrders($qb);
    }

    /**
     * @param list<int> $enrolmentIds
     * @return array<int, ParticipantOrder> enrolment id => order
     */
    public function findLiveByEnrolmentIds(array $enrolmentIds): array
    {
        if ($enrolmentIds === []) {
            return [];
        }

        $qb = $this->createLiveFluent();
        $qb->where(
            'id IN (SELECT participant_order_id FROM participant_order_line WHERE programme_enrolment_id IN %in)',
            $enrolmentIds,
        );
        $qb->orderBy('id')->asc();

        $ordersByEnrolment = [];
        foreach ($this->fetchOrders($qb) as $order) {
            foreach ($order->lines as $line) {
                if ($line->programmeEnrolment !== null) {
                    $ordersByEnrolment[$line->programmeEnrolment->id] = $order;
                }
            }
        }

        return array_intersect_key($ordersByEnrolment, array_flip($enrolmentIds));
    }

    /**
     * @return list<ParticipantOrder>
     */
    public function findLiveWaitingDueBefore(Event $event, DateTimeInterface $before): array
    {
        $qb = $this->createEventFluent($event);
        $this->addLiveWaitingConditions($qb);
        $qb->where('payment.due < %s', DateTimeUtils::formatAtom($before));
        $qb->orderBy('participant_order.id')->asc();

        return $this->fetchOrders($qb);
    }

    /**
     * @return list<int>
     */
    public function findEventIdsWithLiveWaiting(): array
    {
        $qb = $this->createFluent()->removeClause('select')->select('DISTINCT u.event_id');
        $this->joinUser($qb);
        $this->addLiveWaitingConditions($qb);
        $qb->orderBy('u.event_id')->asc();

        /** @var list<Row&object{event_id: int}> $rows */
        $rows = $qb->fetchAll();

        return array_map(static fn (Row $row): int => $row->event_id, $rows);
    }

    public function create(Participant $payer, Payment $payment): ParticipantOrder
    {
        $order = new ParticipantOrder();
        $order->participant = $payer;
        $order->payment = $payment;
        $this->persist($order);

        return $order;
    }

    private function createEventFluent(Event $event): Fluent
    {
        $qb = $this->createFluent();
        $this->joinUser($qb);
        $qb->where('u.event_id = %i', $event->id);

        return $qb;
    }

    private function joinUser(Fluent $qb): void
    {
        $qb->join('participant')->as('participant')->on('participant.id = participant_order.participant_id');
        $qb->join('user')->as('u')->on('u.id = participant.user_id');
    }

    private function createLiveFluent(): Fluent
    {
        $qb = $this->createFluent();
        $this->addLiveConditions($qb);

        return $qb;
    }

    private function addLiveWaitingConditions(Fluent $qb): void
    {
        $this->addLiveConditions($qb);
        $qb->join('payment')->as('payment')->on('payment.id = participant_order.payment_id');
        $qb->where('payment.status = %s', PaymentStatus::Waiting->value);
    }

    private function addLiveConditions(Fluent $qb): void
    {
        $qb->where('participant_order.cancelled_at IS NULL');
        $qb->where('participant_order.expired_at IS NULL');
        $qb->where('participant_order.refunded_at IS NULL');
    }

    /**
     * @return list<ParticipantOrder>
     */
    private function fetchOrders(Fluent $qb): array
    {
        /** @var list<Row> $rows */
        $rows = $qb->fetchAll();

        /** @var array<int, ParticipantOrder> $orders */
        $orders = $this->createEntities($rows);

        return array_values($orders);
    }
}
