<?php

declare(strict_types=1);

namespace kissj\Order;

use kissj\Orm\Order;
use kissj\Orm\Repository;

/**
 * @table participant_order_line
 *
 * @method ParticipantOrderLine get(int $lineId)
 * @method ParticipantOrderLine getOneBy(mixed[] $criteria)
 * @method ParticipantOrderLine[] findBy(mixed[] $criteria, Order[] $orders = [])
 * @method ParticipantOrderLine|null findOneBy(mixed[] $criteria, Order[] $orders = [])
 */
class ParticipantOrderLineRepository extends Repository
{
    public function create(ParticipantOrder $order, OrderLineData $data): ParticipantOrderLine
    {
        $line = new ParticipantOrderLine();
        $line->participantOrder = $order;
        $line->programmeEnrolment = $data->enrolment;
        $line->name = $data->name;
        $line->payerPrice = $data->price->payerPrice;
        $line->memberPrice = $data->price->memberPrice;
        $line->memberCount = $data->price->memberCount;
        $this->persist($line);

        return $line;
    }
}
