<?php

declare(strict_types=1);

namespace kissj\Order;

use Dibi\Row;
use kissj\Event\Event;
use kissj\Orm\EntityNotFoundException;
use kissj\Orm\Order;
use kissj\Orm\Repository;
use kissj\Participant\Participant;
use kissj\Payment\Payment;
use kissj\Programme\ProgrammeEnrolment;
use LeanMapper\Fluent;

/**
 * @table participant_order
 *
 * @method ParticipantOrder get(int $orderId)
 * @method ParticipantOrder getOneBy(mixed[] $criteria)
 * @method ParticipantOrder[] findBy(mixed[] $criteria, Order[] $orders = [])
 * @method ParticipantOrder|null findOneBy(mixed[] $criteria, Order[] $orders = [])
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

    public function findLiveForEnrolment(ProgrammeEnrolment $enrolment): ?ParticipantOrder
    {
        return $this->findLiveByEnrolmentIds([$enrolment->id])[$enrolment->id] ?? null;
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
        $qb->join('participant')->as('participant')->on('participant.id = participant_order.participant_id');
        $qb->join('user')->as('u')->on('u.id = participant.user_id');
        $qb->where('u.event_id = %i', $event->id);

        return $qb;
    }

    private function createLiveFluent(): Fluent
    {
        $qb = $this->createFluent();
        $qb->where('cancelled_at IS NULL');
        $qb->where('expired_at IS NULL');
        $qb->where('refunded_at IS NULL');

        return $qb;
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
