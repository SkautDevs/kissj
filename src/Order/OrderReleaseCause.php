<?php

declare(strict_types=1);

namespace kissj\Order;

enum OrderReleaseCause
{
    case RemovedByAdmin;
    case ProgrammeDeleted;
    case ProgrammeAutoenrolled;
    case TicketTransferred;
    case RegistrationCancelled;

    public function translationKey(bool $isForMember): string
    {
        return match ($this) {
            self::RemovedByAdmin => $isForMember
                ? 'email.order-released.memberRemovedByAdmin'
                : 'email.order-released.removedByAdmin',
            self::ProgrammeDeleted => 'email.order-released.programmeDeleted',
            self::ProgrammeAutoenrolled => 'email.order-released.programmeAutoenrolled',
            self::TicketTransferred => 'email.order-released.ticketTransferred',
            self::RegistrationCancelled => 'email.order-released.registrationCancelled',
        };
    }
}
