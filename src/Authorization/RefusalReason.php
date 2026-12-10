<?php

declare(strict_types=1);

namespace kissj\Authorization;

use kissj\FlashMessages\MessageSeverity;

interface RefusalReason
{
    public function code(): string;

    public function translationKey(): string;

    public function severity(): MessageSeverity;

    public function httpStatus(): int;
}
