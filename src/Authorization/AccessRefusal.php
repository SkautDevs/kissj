<?php

declare(strict_types=1);

namespace kissj\Authorization;

use kissj\FlashMessages\MessageSeverity;

enum AccessRefusal: string implements RefusalReason
{
    case NotLogged = 'notLogged';
    case WrongEvent = 'wrongEvent';
    case AdminOnly = 'adminOnly';
    case ProgrammeAdminOnly = 'programmeAdminOnly';
    case PatrolLeaderOnly = 'patrolLeaderOnly';
    case TroopLeaderOnly = 'troopLeaderOnly';
    case TroopParticipantOnly = 'troopParticipantOnly';
    case TechnicalTeamLeaderOnly = 'technicalTeamLeaderOnly';
    case WrongPatrol = 'wrongPatrol';
    case WrongTroop = 'wrongTroop';
    case WrongTechnicalTeam = 'wrongTechnicalTeam';
    case NotLeader = 'notLeader';
    case BadgesNotAllowed = 'badgesNotAllowed';
    case SubcampAssignmentNotAllowed = 'subcampAssignmentNotAllowed';
    case PaidProgrammesNotAllowed = 'paidProgrammesNotAllowed';
    case OwnerTransferNotAllowed = 'ownerTransferNotAllowed';
    case FoodStatsNotAllowed = 'foodStatsNotAllowed';
    case OpenStatusRequired = 'openStatusRequired';
    case LockedStatusRequired = 'lockedStatusRequired';
    case PaidStatusRequired = 'paidStatusRequired';
    case PaidOrCancelledStatusRequired = 'paidOrCancelledStatusRequired';
    case OwnerTransferAfterEventStart = 'ownerTransferAfterEventStart';
    case LoggedIn = 'loggedIn';
    case RoleChoosed = 'roleChoosed';
    case ChooseRoleNeeded = 'chooseRoleNeeded';
    case FileNotFound = 'fileNotFound';
    case CrossSiteRequest = 'crossSiteRequest';

    public function code(): string
    {
        return $this->value;
    }

    public function translationKey(): string
    {
        return match ($this) {
            self::NotLogged => 'flash.warning.notLogged',
            self::WrongEvent => 'flash.warning.wrongEvent',
            self::AdminOnly => 'flash.error.adminOnly',
            self::ProgrammeAdminOnly => 'flash.error.programmeAdminOnly',
            self::PatrolLeaderOnly => 'flash.error.plOnly',
            self::TroopLeaderOnly => 'flash.error.tlOnly',
            self::TroopParticipantOnly => 'flash.error.tpOnly',
            self::TechnicalTeamLeaderOnly => 'flash.error.ttlOnly',
            self::WrongPatrol => 'flash.error.wrongPatrol',
            self::WrongTroop => 'flash.error.wrongTroop',
            self::WrongTechnicalTeam => 'flash.error.wrongTechnicalTeam',
            self::NotLeader => 'flash.error.notLeader',
            self::BadgesNotAllowed => 'flash.error.badgesNotAllowed',
            self::SubcampAssignmentNotAllowed => 'flash.error.subcampAssignmentNotAllowed',
            self::PaidProgrammesNotAllowed => 'flash.error.paidProgrammesNotAllowed',
            self::OwnerTransferNotAllowed => 'flash.error.ownerTransferNotAllowed',
            self::FoodStatsNotAllowed => 'flash.warning.foodStatsNotAllowed',
            self::OpenStatusRequired => 'flash.error.openStatusRequired',
            self::LockedStatusRequired => 'flash.error.lockedStatusRequired',
            self::PaidStatusRequired => 'flash.error.paidStatusRequired',
            self::PaidOrCancelledStatusRequired => 'flash.error.paidOrCancelledStatusRequired',
            self::OwnerTransferAfterEventStart => 'flash.error.ownerTransferAfterEventStart',
            self::LoggedIn => 'flash.warning.loggedIn',
            self::RoleChoosed => 'flash.warning.roleChoosed',
            self::ChooseRoleNeeded => 'flash.info.chooseRoleNeeded',
            self::FileNotFound => 'flash.error.fileNotFound',
            self::CrossSiteRequest => 'flash.error.crossSiteRequest',
        };
    }

    public function severity(): MessageSeverity
    {
        return match ($this) {
            self::NotLogged,
            self::WrongEvent,
            self::FoodStatsNotAllowed,
            self::OwnerTransferAfterEventStart,
            self::LoggedIn,
            self::RoleChoosed,
                => MessageSeverity::Warning,
            self::ChooseRoleNeeded => MessageSeverity::Info,
            self::AdminOnly,
            self::ProgrammeAdminOnly,
            self::PatrolLeaderOnly,
            self::TroopLeaderOnly,
            self::TroopParticipantOnly,
            self::TechnicalTeamLeaderOnly,
            self::WrongPatrol,
            self::WrongTroop,
            self::WrongTechnicalTeam,
            self::NotLeader,
            self::BadgesNotAllowed,
            self::SubcampAssignmentNotAllowed,
            self::PaidProgrammesNotAllowed,
            self::OwnerTransferNotAllowed,
            self::OpenStatusRequired,
            self::LockedStatusRequired,
            self::PaidStatusRequired,
            self::PaidOrCancelledStatusRequired,
            self::FileNotFound,
            self::CrossSiteRequest,
                => MessageSeverity::Error,
        };
    }

    public function httpStatus(): int
    {
        return match ($this) {
            self::NotLogged,
            self::WrongEvent,
                => 401,
            self::AdminOnly,
            self::ProgrammeAdminOnly,
            self::PatrolLeaderOnly,
            self::TroopLeaderOnly,
            self::TroopParticipantOnly,
            self::TechnicalTeamLeaderOnly,
            self::WrongPatrol,
            self::WrongTroop,
            self::WrongTechnicalTeam,
            self::NotLeader,
            self::BadgesNotAllowed,
            self::SubcampAssignmentNotAllowed,
            self::PaidProgrammesNotAllowed,
            self::OwnerTransferNotAllowed,
            self::FoodStatsNotAllowed,
            self::CrossSiteRequest,
                => 403,
            self::OpenStatusRequired,
            self::LockedStatusRequired,
            self::PaidStatusRequired,
            self::PaidOrCancelledStatusRequired,
            self::OwnerTransferAfterEventStart,
            self::LoggedIn,
            self::RoleChoosed,
            self::ChooseRoleNeeded,
                => 409,
            self::FileNotFound => 404,
        };
    }
}
