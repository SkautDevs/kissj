<?php

declare(strict_types=1);

namespace Tests\Support;

use kissj\Authorization\RefusalReason;
use kissj\FlashMessages\MessageSeverity;

enum TestRefusal: string implements RefusalReason
{
    case Blocked = 'blocked';
    case RoleChanged = 'roleChanged';

    public function code(): string
    {
        return $this->value;
    }

    public function translationKey(): string
    {
        return match ($this) {
            self::Blocked => 'flash.error.transferFailed',
            self::RoleChanged => 'flash.success.ownRoleChanged',
        };
    }

    public function severity(): MessageSeverity
    {
        return match ($this) {
            self::Blocked => MessageSeverity::Error,
            self::RoleChanged => MessageSeverity::Success,
        };
    }

    public function httpStatus(): int
    {
        return match ($this) {
            self::Blocked => 409,
            self::RoleChanged => 403,
        };
    }
}
