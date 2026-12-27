<?php

declare(strict_types=1);

namespace kissj\Programme;

use kissj\Authorization\RefusalReason;
use kissj\FlashMessages\MessageSeverity;

enum ProgrammeEnrolmentRefusal: string implements RefusalReason
{
    case NotPaid = 'notPaid';
    case Closed = 'closed';
    case NotFound = 'notFound';
    case NotPossible = 'notPossible';
    case Started = 'started';
    case WrongRole = 'wrongRole';
    case WrongSubcamp = 'wrongSubcamp';
    case AlreadyEnrolled = 'alreadyEnrolled';
    case NotEnrolled = 'notEnrolled';
    case Conflict = 'conflict';
    case Full = 'full';
    case PriceNotConfirmed = 'priceNotConfirmed';
    case PaidLocked = 'paidLocked';
    case AutoenrolledNoAssign = 'autoenrolledNoAssign';
    case CancelledNoAssign = 'cancelledNoAssign';
    case AlreadyAssigned = 'alreadyAssigned';
    case NotAssigned = 'notAssigned';

    public function code(): string
    {
        return $this->value;
    }

    public function translationKey(): string
    {
        return match ($this) {
            self::NotPaid => 'flash.warning.programmeNotPaid',
            self::Closed => 'flash.warning.programmeEnrolmentClosed',
            self::NotFound => 'flash.error.programmeNotFound',
            self::NotPossible => 'flash.warning.programmeNotPossible',
            self::Started => 'flash.warning.programmeStarted',
            self::WrongRole => 'flash.warning.programmeWrongRole',
            self::WrongSubcamp => 'flash.warning.programmeWrongSubcamp',
            self::AlreadyEnrolled => 'flash.warning.programmeAlreadyEnrolled',
            self::NotEnrolled => 'flash.warning.programmeNotEnrolled',
            self::Conflict => 'flash.warning.programmeConflict',
            self::Full => 'flash.warning.programmeFull',
            self::PriceNotConfirmed => 'flash.warning.programmePriceNotConfirmed',
            self::PaidLocked => 'flash.warning.programmePaidLocked',
            self::AutoenrolledNoAssign => 'flash.warning.programmeAutoenrolledNoAssign',
            self::CancelledNoAssign => 'flash.warning.programmeCancelledNoAssign',
            self::AlreadyAssigned => 'flash.warning.programmeAlreadyAssigned',
            self::NotAssigned => 'flash.warning.programmeNotAssigned',
        };
    }

    public function severity(): MessageSeverity
    {
        return match ($this) {
            self::NotFound => MessageSeverity::Error,
            self::NotPaid,
            self::Closed,
            self::NotPossible,
            self::Started,
            self::WrongRole,
            self::WrongSubcamp,
            self::AlreadyEnrolled,
            self::NotEnrolled,
            self::Conflict,
            self::Full,
            self::PriceNotConfirmed,
            self::PaidLocked,
            self::AutoenrolledNoAssign,
            self::CancelledNoAssign,
            self::AlreadyAssigned,
            self::NotAssigned => MessageSeverity::Warning,
        };
    }

    public function httpStatus(): int
    {
        return match ($this) {
            self::NotPaid,
            self::Closed,
            self::NotFound,
            self::NotPossible,
            self::Started,
            self::WrongRole,
            self::WrongSubcamp,
            self::AlreadyEnrolled,
            self::NotEnrolled,
            self::Conflict,
            self::Full,
            self::PriceNotConfirmed,
            self::PaidLocked => 400,
            self::AutoenrolledNoAssign,
            self::CancelledNoAssign,
            self::AlreadyAssigned,
            self::NotAssigned => 409,
        };
    }
}
