<?php

declare(strict_types=1);

namespace kissj\Deal;

use kissj\Authorization\RefusalReason;
use kissj\FlashMessages\MessageSeverity;

enum DealRefusal: string implements RefusalReason
{
    case UnknownDeal = 'unknownDeal';
    case UnknownToken = 'unknownToken';

    public function code(): string
    {
        return $this->value;
    }

    public function translationKey(): string
    {
        return match ($this) {
            self::UnknownDeal => 'flash.warning.dealUnknown',
            self::UnknownToken => 'flash.warning.dealTokenUnknown',
        };
    }

    public function severity(): MessageSeverity
    {
        return MessageSeverity::Warning;
    }

    public function httpStatus(): int
    {
        return 404;
    }
}
