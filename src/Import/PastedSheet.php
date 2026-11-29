<?php

declare(strict_types=1);

namespace kissj\Import;

readonly class PastedSheet
{
    /**
     * @param array<int, list<string>> $rows
     */
    public function __construct(
        public string $headerLine,
        public array $rows,
    ) {
    }
}
