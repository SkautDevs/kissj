<?php

declare(strict_types=1);

namespace kissj\Participant\Troop;

use kissj\Authorization\RefusalReason;
use kissj\FlashMessages\MessageSeverity;

enum TroopRefusal: string implements RefusalReason
{
    case LeaderNotOpen = 'leaderNotOpen';
    case LeaderNotFound = 'leaderNotFound';
    case LeaderPaid = 'leaderPaid';
    case ParticipantNotFound = 'participantNotFound';
    case ParticipantPaid = 'participantPaid';
    case ParticipantHasTroop = 'participantHasTroop';
    case ParticipantCannotTie = 'participantCannotTie';
    case UntieParticipantNotFound = 'untieParticipantNotFound';
    case UntieParticipantPaid = 'untieParticipantPaid';
    case SwapStatusMismatch = 'swapStatusMismatch';

    public function code(): string
    {
        return $this->value;
    }

    public function translationKey(): string
    {
        return match ($this) {
            self::LeaderNotOpen => 'flash.warning.troopLeaderNotOpen',
            self::LeaderNotFound => 'flash.warning.troopLeaderNotFoundTieNotPossible',
            self::LeaderPaid => 'flash.warning.troopLeaderPaidTieNotPossible',
            self::ParticipantNotFound => 'flash.warning.troopParticipantNotFoundTieNotPossible',
            self::ParticipantPaid => 'flash.warning.troopParticipantPaidTieNotPossible',
            self::ParticipantHasTroop => 'flash.warning.troopParticipantHasTroopTieNotPossible',
            self::ParticipantCannotTie => 'flash.warning.troopParticipantCannotTieInStatus',
            self::UntieParticipantNotFound => 'flash.warning.troopParticipantNotFoundUntieNotPossible',
            self::UntieParticipantPaid => 'flash.warning.troopParticipantPaidUntieNotPossible',
            self::SwapStatusMismatch => 'flash.warning.troopSwapStatusMismatch',
        };
    }

    public function severity(): MessageSeverity
    {
        return MessageSeverity::Warning;
    }

    public function httpStatus(): int
    {
        return match ($this) {
            self::LeaderNotFound,
            self::ParticipantNotFound,
            self::UntieParticipantNotFound => 404,
            self::LeaderNotOpen,
            self::LeaderPaid,
            self::ParticipantPaid,
            self::ParticipantHasTroop,
            self::ParticipantCannotTie,
            self::UntieParticipantPaid,
            self::SwapStatusMismatch => 409,
        };
    }
}
