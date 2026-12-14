<?php

declare(strict_types=1);

namespace kissj\Participant;

use kissj\Authorization\RefusalReason;
use kissj\FlashMessages\MessageSeverity;

enum ParticipantRefusal: string implements RefusalReason
{
    case AlreadyApproved = 'alreadyApproved';
    case TroopParticipantsNotApproved = 'troopParticipantsNotApproved';
    case CannotReturnToApproval = 'cannotReturnToApproval';
    case NotWaitingForApproval = 'notWaitingForApproval';

    public function code(): string
    {
        return $this->value;
    }

    public function translationKey(): string
    {
        return match ($this) {
            self::AlreadyApproved => 'flash.warning.notApproved',
            self::TroopParticipantsNotApproved => 'flash.warning.troopParticipantsNotApproved',
            self::CannotReturnToApproval => 'flash.warning.cannotReturnToApproval',
            self::NotWaitingForApproval => 'flash.warning.notWaitingForApproval',
        };
    }

    public function severity(): MessageSeverity
    {
        return MessageSeverity::Warning;
    }

    public function httpStatus(): int
    {
        return 409;
    }
}
