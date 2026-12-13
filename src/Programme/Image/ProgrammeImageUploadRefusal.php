<?php

declare(strict_types=1);

namespace kissj\Programme\Image;

use kissj\Authorization\RefusalReason;
use kissj\FlashMessages\MessageSeverity;

enum ProgrammeImageUploadRefusal: string implements RefusalReason
{
    case TooManyPixels = 'tooManyPixels';
    case Undecodable = 'undecodable';

    public function code(): string
    {
        return $this->value;
    }

    public function translationKey(): string
    {
        return match ($this) {
            self::TooManyPixels => 'flash.warning.programmeImageTooManyPixels',
            self::Undecodable => 'flash.warning.invalidFileType',
        };
    }

    public function severity(): MessageSeverity
    {
        return MessageSeverity::Warning;
    }

    public function httpStatus(): int
    {
        return match ($this) {
            self::TooManyPixels => 413,
            self::Undecodable => 415,
        };
    }
}
