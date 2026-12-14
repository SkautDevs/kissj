<?php

declare(strict_types=1);

namespace kissj\Device;

use kissj\Authorization\RefusalReason;
use kissj\FlashMessages\MessageSeverity;

enum DevicePairingRefusal: string implements RefusalReason
{
    case TooManyAttempts = 'tooManyAttempts';
    case InvalidCode = 'invalidCode';
    case CodeAlreadyUsed = 'codeAlreadyUsed';

    public function code(): string
    {
        return $this->value;
    }

    public function translationKey(): string
    {
        return match ($this) {
            self::TooManyAttempts => 'flash.warning.devicePairingTooManyAttempts',
            self::InvalidCode => 'flash.warning.devicePairingCodeInvalid',
            self::CodeAlreadyUsed => 'flash.warning.devicePairingCodeUsed',
        };
    }

    public function severity(): MessageSeverity
    {
        return MessageSeverity::Warning;
    }

    public function httpStatus(): int
    {
        return match ($this) {
            self::TooManyAttempts => 429,
            self::InvalidCode => 400,
            self::CodeAlreadyUsed => 409,
        };
    }
}
