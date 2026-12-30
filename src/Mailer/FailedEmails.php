<?php

declare(strict_types=1);

namespace kissj\Mailer;

class FailedEmails
{
    private int $count = 0;

    public function add(): void
    {
        $this->count++;
    }

    public function isEmpty(): bool
    {
        return $this->count === 0;
    }
}
