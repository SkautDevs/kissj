<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Fixture\BrokenRef;

readonly class NotASchema
{
    public function __construct(
        public string $name,
    ) {
    }
}
