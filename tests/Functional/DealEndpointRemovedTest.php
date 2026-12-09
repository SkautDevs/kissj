<?php

declare(strict_types=1);

namespace Tests\Functional;

use Slim\Exception\HttpNotFoundException;
use Slim\Interfaces\RouteInterface;
use Tests\AppTestCase;

class DealEndpointRemovedTest extends AppTestCase
{
    public function testDealRouteIsGone(): void
    {
        $app = $this->getTestApp();

        $routeNames = array_map(
            static fn (RouteInterface $route): ?string => $route->getName(),
            array_values($app->getRouteCollector()->getRoutes()),
        );
        self::assertNotContains('deal-catch-data-from-google-form', $routeNames);

        $request = $this->createRequest('/v3/deal', 'POST')->withHeader('Authorization', 'Bearer any-key');

        $this->expectException(HttpNotFoundException::class);
        $app->handle($request);
    }
}
