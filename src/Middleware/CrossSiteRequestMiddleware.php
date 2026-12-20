<?php

declare(strict_types=1);

namespace kissj\Middleware;

use kissj\Authorization\AccessRefusal;
use kissj\Authorization\RefusalException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as ResponseHandler;
use Psr\Log\LoggerInterface;
use Slim\Routing\RouteContext;

class CrossSiteRequestMiddleware extends BaseMiddleware
{
    private const array SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];
    private const array SAME_SITE_FETCHES = ['same-origin', 'none'];
    private const array ROUTES_OPEN_TO_OTHER_SITES = [
        // here goes allowed POST calls
        'skautisRedirect',
    ];

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    public function process(Request $request, ResponseHandler $handler): Response
    {
        if (in_array($request->getMethod(), self::SAFE_METHODS, true)) {
            return $handler->handle($request);
        }

        $routeName = RouteContext::fromRequest($request)->getRoute()?->getName();
        if (in_array($routeName, self::ROUTES_OPEN_TO_OTHER_SITES, true)) {
            return $handler->handle($request);
        }

        if ($this->isFromSameSite($request) === false) {
            $this->logger->warning('Cross-site request refused', [
                'route' => $routeName,
                'secFetchSite' => $request->getHeaderLine('Sec-Fetch-Site'),
                'origin' => $request->getHeaderLine('Origin'),
            ]);

            throw new RefusalException(AccessRefusal::CrossSiteRequest);
        }

        return $handler->handle($request);
    }

    private function isFromSameSite(Request $request): bool
    {
        if ($request->hasHeader('Sec-Fetch-Site')) {
            return in_array($request->getHeaderLine('Sec-Fetch-Site'), self::SAME_SITE_FETCHES, true);
        }

        if ($request->hasHeader('Origin')) {
            return $this->isOriginOfHost($request->getHeaderLine('Origin'), $request->getUri()->getHost());
        }

        return true;
    }

    private function isOriginOfHost(string $origin, string $host): bool
    {
        $originHost = parse_url($origin, PHP_URL_HOST);

        return is_string($originHost) && strtolower($originHost) === strtolower($host);
    }
}
