<?php

declare(strict_types=1);

namespace kissj\FileHandler;

use kissj\Authorization\RefusalReason;
use kissj\FlashMessages\MessageSeverity;

enum UploadRefusal: string implements RefusalReason
{
    case RequestTooLarge = 'requestTooLarge';
    case TooBig = 'tooBig';
    case InvalidType = 'invalidType';
    case General = 'general';

    public function code(): string
    {
        return $this->value;
    }

    public function translationKey(): string
    {
        return match ($this) {
            self::RequestTooLarge => 'flash.error.requestTooLarge',
            self::TooBig => 'flash.warning.fileTooBig',
            self::InvalidType => 'flash.warning.invalidFileType',
            self::General => 'flash.warning.fileGeneral',
        };
    }

    public function severity(): MessageSeverity
    {
        return match ($this) {
            self::RequestTooLarge => MessageSeverity::Error,
            self::TooBig, self::InvalidType, self::General => MessageSeverity::Warning,
        };
    }

    public function httpStatus(): int
    {
        return match ($this) {
            self::RequestTooLarge, self::TooBig => 413,
            self::InvalidType => 415,
            self::General => 400,
        };
    }
}
