<?php

declare(strict_types=1);

namespace Tests\Postgres;

readonly class WorkerOutcome
{
    public function __construct(
        public ?string $value,
        public ?string $refusal,
        public ?string $error,
    ) {
    }

    public function isSuccess(): bool
    {
        return $this->refusal === null && $this->error === null;
    }
}
