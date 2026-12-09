<?php

declare(strict_types=1);

namespace kissj\Middleware;

use kissj\ApiClient\ApiClientAuthenticator;
use kissj\ApiClient\ApiClientRefusedException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as ResponseHandler;

class ApiClientMiddleware extends BaseMiddleware
{
    public function __construct(
        private readonly ApiClientAuthenticator $apiClientAuthenticator,
    ) {
    }

    public function process(Request $request, ResponseHandler $handler): Response
    {
        try {
            $apiClient = $this->apiClientAuthenticator->authenticate($request);
        } catch (ApiClientRefusedException $exception) {
            return $this->createUnauthorizedResponse($exception->getMessage());
        }

        return $handler->handle(
            $request
                ->withAttribute('authorizedEvent', $apiClient->event)
                ->withAttribute('apiClient', $apiClient),
        );
    }
}
