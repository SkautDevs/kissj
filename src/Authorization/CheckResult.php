<?php

declare(strict_types=1);

namespace kissj\Authorization;

readonly class CheckResult
{
    /**
     * @param list<Refusal> $refusals
     * @param list<Refusal> $notices
     */
    public function __construct(
        public array $refusals = [],
        public array $notices = [],
    ) {
    }

    public function isAllowed(): bool
    {
        return $this->refusals === [];
    }

    /**
     * @return list<string>
     */
    public function refusalCodes(): array
    {
        return array_map(static fn (Refusal $refusal): string => $refusal->reason->code(), $this->refusals);
    }
}
