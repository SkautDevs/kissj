<?php

declare(strict_types=1);

namespace kissj\Order;

use kissj\Orm\EntityDatetime;
use kissj\Programme\ProgrammeEnrolment;

/**
 * @property int                     $id
 * @property ParticipantOrder        $participantOrder m:hasOne
 * @property ProgrammeEnrolment|null $programmeEnrolment m:hasOne
 * @property string                  $name
 * @property int                     $payerPrice
 * @property int                     $memberPrice
 * @property int                     $memberCount
 */
class ParticipantOrderLine extends EntityDatetime
{
    public function getPrice(): Price
    {
        return new Price($this->payerPrice, $this->memberPrice, $this->memberCount);
    }
}
