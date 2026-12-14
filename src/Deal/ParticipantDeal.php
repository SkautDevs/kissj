<?php

declare(strict_types=1);

namespace kissj\Deal;

use DateTimeInterface;

readonly class ParticipantDeal
{
    public function __construct(
        public string $slug,
        public bool $isDone,
        public ?DateTimeInterface $doneAt,
        public ?string $link,
    ) {
    }
}
