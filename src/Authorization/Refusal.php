<?php

declare(strict_types=1);

namespace kissj\Authorization;

readonly class Refusal
{
    /**
     * @param array<string, string> $translationParams
     */
    public function __construct(
        public RefusalReason $reason,
        public array $translationParams = [],
    ) {
    }
}
