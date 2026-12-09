<?php

declare(strict_types=1);

namespace kissj\ApiClient;

use Attribute;

#[Attribute(Attribute::TARGET_METHOD)]
readonly class AcceptsApiClients
{
    /** @var list<ApiClientType> */
    public array $types;

    public function __construct(ApiClientType ...$types)
    {
        $this->types = array_values($types);
    }
}
