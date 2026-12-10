<?php

declare(strict_types=1);

namespace Tests\Support;

use Psr\Http\Message\ResponseInterface;

readonly class FollowedRequest
{
    /**
     * @param list<string> $paths
     * @param list<array{type: string, message: string}> $shownMessages
     */
    public function __construct(
        public ResponseInterface $response,
        public array $paths,
        public array $shownMessages,
    ) {
    }

    public function finalPath(): string
    {
        return $this->paths[count($this->paths) - 1];
    }
}
