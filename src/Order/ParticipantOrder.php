<?php

declare(strict_types=1);

namespace kissj\Order;

use DateTimeInterface;
use kissj\Orm\EntityDatetime;
use kissj\Participant\Participant;
use kissj\Payment\Payment;

/**
 * @property int                    $id
 * @property Participant            $participant m:hasOne
 * @property Payment                $payment m:hasOne
 * @property ParticipantOrderLine[] $lines m:belongsToMany
 * @property DateTimeInterface|null $cancelledAt m:passThru(dateFromString|dateToString)
 * @property DateTimeInterface|null $expiredAt m:passThru(dateFromString|dateToString)
 * @property DateTimeInterface|null $refundedAt m:passThru(dateFromString|dateToString)
 */
class ParticipantOrder extends EntityDatetime
{
    protected function initDefaults(): void
    {
        parent::initDefaults();
        $this->cancelledAt = null;
        $this->expiredAt = null;
        $this->refundedAt = null;
    }

    /**
     * @return list<string> names of the people the payer pays for, empty when the order is for the payer
     */
    public function getMemberNames(): array
    {
        $names = [];
        foreach ($this->lines as $line) {
            $participant = $line->programmeEnrolment?->participant;
            if ($participant !== null && $participant->id !== $this->participant->id) {
                $names[] = $participant->getFullName();
            }
        }

        return $names;
    }

    public function getStatus(): OrderStatus
    {
        return OrderStatus::derive(
            $this->payment->status,
            $this->cancelledAt,
            $this->expiredAt,
            $this->refundedAt,
        );
    }

    public function isLive(): bool
    {
        return $this->cancelledAt === null
            && $this->expiredAt === null
            && $this->refundedAt === null;
    }
}
