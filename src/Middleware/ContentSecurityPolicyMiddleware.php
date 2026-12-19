<?php

declare(strict_types=1);

namespace kissj\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;

class ContentSecurityPolicyMiddleware extends BaseMiddleware
{
    public function __construct(private readonly ContentSecurityPolicy $policy)
    {
    }

    public function process(Request $request, RequestHandler $handler): Response
    {
        $response = $handler->handle($request);
        $contentType = $response->getHeaderLine('Content-Type');

        if (
            $response->hasHeader('Content-Security-Policy')
            || ($contentType !== '' && str_starts_with(strtolower($contentType), 'text/html') === false)
        ) {
            return $response;
        }

        return $response->withHeader('Content-Security-Policy', $this->policy->getHeaderValue($request));
    }
}
