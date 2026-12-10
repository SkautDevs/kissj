<?php

declare(strict_types=1);

namespace kissj\Participant\Admin;

use kissj\Authorization\RefusalReason;
use kissj\FlashMessages\MessageSeverity;

enum PaymentTransferRefusal: string implements RefusalReason
{
    case ParticipantMissing = 'participantMissing';
    case SameParticipant = 'sameParticipant';
    case GroupMemberNotSupported = 'groupMemberNotSupported';
    case DifferentRole = 'differentRole';
    case SenderNotPaid = 'senderNotPaid';
    case SenderHasNoPayment = 'senderHasNoPayment';
    case RecipientPaidOrCancelled = 'recipientPaidOrCancelled';
    case RecipientNotApproved = 'recipientNotApproved';
    case RecipientLeaderHasParticipants = 'recipientLeaderHasParticipants';
    case RecipientHasTroop = 'recipientHasTroop';
    case PatrolLeaderNotSupported = 'patrolLeaderNotSupported';
    case TechnicalTeamLeaderNotSupported = 'technicalTeamLeaderNotSupported';
    case DifferentScarfs = 'differentScarfs';
    case TransferFailed = 'transferFailed';

    public function code(): string
    {
        return $this->value;
    }

    public function translationKey(): string
    {
        return match ($this) {
            self::ParticipantMissing => 'flash.warning.nullParticipants',
            self::SameParticipant => 'flash.warning.differentParticipants',
            self::GroupMemberNotSupported => 'flash.warning.groupMemberNotSupported',
            self::DifferentRole => 'flash.warning.sameRole',
            self::SenderNotPaid => 'flash.warning.notPaid',
            self::SenderHasNoPayment => 'flash.warning.senderHasNoPayment',
            self::RecipientPaidOrCancelled => 'flash.warning.isPaid',
            self::RecipientNotApproved => 'flash.warning.recipientNotApproved',
            self::RecipientLeaderHasParticipants => 'flash.warning.troopLeaderHasParticipants',
            self::RecipientHasTroop => 'flash.warning.recipientHasTroop',
            self::PatrolLeaderNotSupported => 'flash.warning.patrolLeaderNotSupported',
            self::TechnicalTeamLeaderNotSupported => 'flash.warning.technicalTeamLeaderNotSupported',
            self::DifferentScarfs => 'flash.info.differentScarfs',
            self::TransferFailed => 'flash.error.transferFailed',
        };
    }

    public function severity(): MessageSeverity
    {
        return match ($this) {
            self::ParticipantMissing,
            self::SameParticipant,
            self::GroupMemberNotSupported,
            self::DifferentRole,
            self::SenderNotPaid,
            self::SenderHasNoPayment,
            self::RecipientPaidOrCancelled,
            self::RecipientNotApproved,
            self::RecipientLeaderHasParticipants,
            self::RecipientHasTroop,
            self::PatrolLeaderNotSupported,
            self::TechnicalTeamLeaderNotSupported => MessageSeverity::Warning,
            self::DifferentScarfs => MessageSeverity::Info,
            self::TransferFailed => MessageSeverity::Error,
        };
    }

    public function httpStatus(): int
    {
        return 409;
    }
}
