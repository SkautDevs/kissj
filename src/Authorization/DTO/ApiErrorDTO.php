<?php

declare(strict_types=1);

namespace kissj\Authorization\DTO;

readonly class ApiErrorDTO
{
    public function __construct(
        public string $error,
        public string $message,
    ) {
    }
}
