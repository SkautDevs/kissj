<?php

declare(strict_types=1);

namespace kissj\Deal;

use kissj\Authorization\RefusalReason;
use kissj\FlashMessages\MessageSeverity;

enum DealRefusal: string implements RefusalReason
{
    case UnknownDeal = 'unknownDeal';

    public function code(): string
    {
        return $this->value;
    }

    public function translationKey(): string
    {
        return 'flash.warning.dealUnknown';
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
