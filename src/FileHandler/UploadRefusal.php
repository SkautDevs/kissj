<?php

declare(strict_types=1);

namespace kissj\FileHandler;

use kissj\Authorization\RefusalReason;
use kissj\FlashMessages\MessageSeverity;

enum UploadRefusal: string implements RefusalReason
{
    case RequestTooLarge = 'requestTooLarge';

    public function code(): string
    {
        return $this->value;
    }

    public function translationKey(): string
    {
        return match ($this) {
            self::RequestTooLarge => 'flash.error.requestTooLarge',
        };
    }

    public function severity(): MessageSeverity
    {
        return match ($this) {
            self::RequestTooLarge => MessageSeverity::Error,
        };
    }

    public function httpStatus(): int
    {
        return match ($this) {
            self::RequestTooLarge => 413,
        };
    }
}
