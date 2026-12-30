<?php

declare(strict_types=1);

namespace kissj\Participant\DTO;

readonly class AdminActionNoticesDTO
{
    /**
     * @param list<string> $notices
     */
    public function __construct(
        public array $notices,
    ) {
    }
}
