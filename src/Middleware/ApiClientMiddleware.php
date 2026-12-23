<?php

declare(strict_types=1);

namespace kissj\Middleware;

use kissj\ApiClient\ApiClient;
use kissj\ApiClient\ApiClientRefusedException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as ResponseHandler;
use Psr\Log\LoggerInterface;

/**
 * Lets through only a request whose API key EventInfoMiddleware matched to a client the route accepts.
 */
class ApiClientMiddleware extends BaseMiddleware
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    public function process(Request $request, ResponseHandler $handler): Response
    {
        if ($request->getAttribute(self::API_CLIENT_ATTRIBUTE) instanceof ApiClient) {
            return $handler->handle($request);
        }

        $refusal = $request->getAttribute(self::API_CLIENT_REFUSAL_ATTRIBUTE);
        if ($refusal instanceof ApiClientRefusedException) {
            return $this->createUnauthorizedResponse($refusal->getMessage());
        }

        // nobody looked for a client, because the route has no attribute that says which clients it accepts
        $this->logger->error('API client route has no AcceptsApiClients attribute');

        return $this->createUnauthorizedResponse('route accepts no api client');
    }
}
