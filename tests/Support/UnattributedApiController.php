<?php

declare(strict_types=1);

namespace Tests\Support;

use Psr\Http\Message\ResponseInterface as Response;

class UnattributedApiController
{
    public function handle(Response $response): Response
    {
        return $response;
    }
}
