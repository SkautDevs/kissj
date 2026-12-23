<?php

declare(strict_types=1);

namespace Tests\Functional;

use Dibi\UniqueConstraintViolationException;
use kissj\ApiClient\ApiClientRepository;
use kissj\ApiClient\ApiClientType;
use kissj\Application\DateTimeUtils;
use kissj\Event\EventRepository;
use LogicException;
use Psr\Container\ContainerInterface;
use Slim\App;
use Slim\Interfaces\RouteInterface;
use Slim\Interfaces\RouteResolverInterface;
use Slim\Psr7\Request;
use Tests\AppTestCase;
use Throwable;

class ApiRouteGuardTest extends AppTestCase
{
    private const string EVENT_SLUG = 'test-event-slug';
    private const string API_PATH_PREFIX = '/v3/';
    private const string UNKNOWN_KEY = 'route-guard-unknown-key';
    private const string DUPLICATE_KEY_EVENT_SLUG = 'route-guard-duplicate-key-event';
    private const string ENDED_CLIENTS_EVENT_SLUG = 'route-guard-ended-clients-event';

    private const array KEYS = [
        'entry' => 'route-guard-entry-key',
        'security' => 'route-guard-security-key',
        'medical' => 'route-guard-medical-key',
        'event' => 'route-guard-event-key',
    ];

    private const array ENDED_KEYS = [
        'entry' => 'route-guard-ended-entry-key',
        'security' => 'route-guard-ended-security-key',
        'medical' => 'route-guard-ended-medical-key',
        'event' => 'route-guard-ended-event-key',
    ];

    private const array ACCEPTED_TYPES_BY_GUARD = [
        'entry' => ['entry'],
        'vendor' => ['security', 'medical'],
        'event' => ['event'],
        'adminSession' => [],
    ];

    private const array GUARD_BY_ROUTE_NAME = [
        'health' => 'public',
        'event-stats-api' => 'public',
        'entry' => 'entry',
        'entry-list' => 'entry',
        'entry-participant-from-web-app' => 'entry',
        'entry-group-from-web-app' => 'entry',
        'leave-participant-from-web-app' => 'entry',
        'leave-group-from-web-app' => 'entry',
        'vendor-bearer-check' => 'vendor',
        'vendor-participant-by-tie-code' => 'vendor',
        'programme-api-list' => 'event',
        'programme-api-occupancy' => 'event',
        'programme-api-enrolments' => 'event',
        'programme-api-programme-participants' => 'event',
        'programme-api-participant-by-session' => 'event',
        'programme-api-enrol' => 'event',
        'programme-api-withdraw' => 'event',
        'programme-api-swap' => 'event',
        'participant-api-roles' => 'event',
        'participant-api-subcamps' => 'event',
        'participant-api-deals' => 'event',
        'programme-api-image' => 'public',
        'programme-api-image-thumb' => 'public',
        'deal-api-read' => 'public',
        'deal-api-complete' => 'public',
        'device-api-pairing-start' => 'event',
        'device-api-pairing-poll' => 'event',
        'device-api-session-revoke' => 'event',
        'device-api-login-exchange' => 'event',
        'admin-change-note' => 'adminSession',
        'admin-approve-json' => 'adminSession',
        'admin-confirm-payment-json' => 'adminSession',
    ];

    public function testEveryGuardedApiRouteRejectsMissingAndWrongCredentials(): void
    {
        $app = $this->getTestApp();
        $this->setEventKeys($app);

        $failures = [];
        $checkedCount = 0;
        foreach ($this->getApiRoutes($app) as $route) {
            $guard = self::GUARD_BY_ROUTE_NAME[$route->getName() ?? '']
                ?? throw new LogicException('v3 route ' . $route->getPattern() . ' is missing from the guard map');
            if ($guard === 'public') {
                continue;
            }

            $path = $this->fillPlaceholders($route->getPattern());
            foreach ($route->getMethods() as $method) {
                if ($method === 'OPTIONS') {
                    continue;
                }

                foreach ($this->getRejectedApiKeys($guard) as $apiKey) {
                    $checkedCount++;
                    $failure = $this->findRejectionFailure(
                        $app->getRouteResolver(),
                        $route,
                        $guard,
                        $method,
                        $path,
                        $apiKey,
                    );
                    if ($failure !== null) {
                        $failures[] = $failure;
                    }
                }
            }
        }

        self::assertSame([], $failures, 'api route accepted missing or wrong credentials');
        self::assertGreaterThanOrEqual(
            50,
            $checkedCount,
            'too few requests checked, the route list or guard map is broken',
        );
    }

    public function testEveryStoredKeyResolvesToOneClientOfTheTestEventOnly(): void
    {
        $app = $this->getTestApp();
        $this->setEventKeys($app);
        $apiClientRepository = $this->getService($app, ApiClientRepository::class);
        $now = DateTimeUtils::getDateTime();

        foreach (self::KEYS as $type => $key) {
            $apiClients = $apiClientRepository->findCurrentByKey($key, $now);
            self::assertCount(1, $apiClients, $type);
            self::assertSame(self::EVENT_SLUG, $apiClients[0]->event->slug);
            self::assertSame(ApiClientType::from($type), $apiClients[0]->clientType);
        }
        foreach (self::ENDED_KEYS as $key) {
            self::assertSame([], $apiClientRepository->findCurrentByKey($key, $now));
        }
        self::assertSame([], $apiClientRepository->findCurrentByKey(self::UNKNOWN_KEY, $now));

        $allKeys = [...array_values(self::KEYS), ...array_values(self::ENDED_KEYS), self::UNKNOWN_KEY];
        self::assertNotContains('', $allKeys);
        self::assertCount(count($allKeys), array_unique($allKeys));
    }

    public function testKeyIsUniquePerTypeAcrossEvents(): void
    {
        $app = $this->getTestApp();
        $otherEvent = $this->getTypedTestEvent($app, 'default', self::DUPLICATE_KEY_EVENT_SLUG);
        $this->setEventKeys($app);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->createApiClientForTest($app->getContainer(), $otherEvent, ApiClientType::Event, self::KEYS['event']);
    }

    public function testAnonymousPreflightIsAnsweredByCorsMiddleware(): void
    {
        $app = $this->getTestApp();

        $failures = [];
        $checkedCount = 0;
        foreach ($this->getApiRoutes($app) as $route) {
            if (in_array('OPTIONS', $route->getMethods(), true) === false) {
                continue;
            }

            $checkedCount++;
            $path = $this->fillPlaceholders($route->getPattern());
            $failure = $this->findPreflightFailure($app->getRouteResolver(), $route, $path);
            if ($failure !== null) {
                $failures[] = $failure;
            }
        }

        self::assertSame([], $failures, 'anonymous preflight was not short-circuited by CORS middleware');
        self::assertGreaterThanOrEqual(7, $checkedCount, 'too few preflight routes checked');
    }

    public function testGuardMapMatchesApiRoutesExactly(): void
    {
        $routeNames = [];
        $unmapped = [];
        foreach ($this->getApiRoutes($this->getTestApp()) as $route) {
            $name = $route->getName();
            if ($name === null) {
                $unmapped[] = '(unnamed) ' . $route->getPattern();
                continue;
            }

            $routeNames[] = $name;
            if (array_key_exists($name, self::GUARD_BY_ROUTE_NAME) === false) {
                $unmapped[] = $name;
            }
        }

        $stale = array_values(array_diff(array_keys(self::GUARD_BY_ROUTE_NAME), $routeNames));

        self::assertSame([], $unmapped, 'v3 route is missing from the guard map');
        self::assertSame([], $stale, 'guard map entry names no v3 route');
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function setEventKeys(App $app): void
    {
        $event = $this->getService($app, EventRepository::class)->findBySlug(self::EVENT_SLUG)
            ?? throw new LogicException('seeded event ' . self::EVENT_SLUG . ' not found');
        $endedClientsEvent = $this->getTypedTestEvent($app, 'default', self::ENDED_CLIENTS_EVENT_SLUG);
        $endedAt = DateTimeUtils::getDateTime('-1 minute');

        foreach (self::KEYS as $type => $key) {
            $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::from($type), $key);
        }
        foreach (self::ENDED_KEYS as $type => $key) {
            $this->createApiClientForTest(
                $app->getContainer(),
                $endedClientsEvent,
                ApiClientType::from($type),
                $key,
                $endedAt,
            );
        }
    }

    /**
     * @param App<ContainerInterface> $app
     * @return list<RouteInterface>
     */
    private function getApiRoutes(App $app): array
    {
        return array_values(array_filter(
            $app->getRouteCollector()->getRoutes(),
            static fn (RouteInterface $route): bool => str_starts_with($route->getPattern(), self::API_PATH_PREFIX),
        ));
    }

    /**
     * @return list<?string>
     */
    private function getRejectedApiKeys(string $guard): array
    {
        $acceptedTypes = self::ACCEPTED_TYPES_BY_GUARD[$guard] ?? throw new LogicException('unknown guard ' . $guard);
        $wrongKeys = array_values(array_diff_key(self::KEYS, array_flip($acceptedTypes)));
        $endedKeys = array_values(array_intersect_key(self::ENDED_KEYS, array_flip($acceptedTypes)));

        if ($guard === 'adminSession') {
            return [null, ...$wrongKeys];
        }

        return [null, ...$wrongKeys, ...$endedKeys, self::UNKNOWN_KEY];
    }

    private function createGuardRequest(string $path, string $method, ?string $apiKey): Request
    {
        $request = $this->createRequest($path, $method);
        if ($apiKey === null) {
            return $request;
        }

        return $request->withHeader('Authorization', 'Bearer ' . $apiKey);
    }

    private function findRejectionFailure(
        RouteResolverInterface $routeResolver,
        RouteInterface $route,
        string $guard,
        string $method,
        string $path,
        ?string $apiKey,
    ): ?string {
        $label = sprintf('%s %s %s with key %s', $route->getName() ?? '(unnamed)', $method, $path, $apiKey ?? '(none)');

        $routeMismatch = $this->findRouteMismatch($routeResolver, $route, $method, $path, $label);
        if ($routeMismatch !== null) {
            return $routeMismatch;
        }

        $request = $this->createGuardRequest($path, $method, $apiKey);
        $expectedAuthorization = $apiKey === null ? '' : 'Bearer ' . $apiKey;
        if ($request->getHeaderLine('Authorization') !== $expectedAuthorization) {
            return sprintf('%s: request carries Authorization "%s"', $label, $request->getHeaderLine('Authorization'));
        }

        $_SESSION = [];
        try {
            $response = $this->getTestApp(false)->handle($request);
        } catch (Throwable $exception) {
            return sprintf('%s: threw %s: %s', $label, $exception::class, $exception->getMessage());
        }

        $status = $response->getStatusCode();
        $location = $response->getHeaderLine('Location');
        if ($guard === 'adminSession' && $status === 401 && $this->decodeJson($response)['error'] === 'notLogged') {
            return null;
        }
        if ($guard !== 'adminSession' && $status === 401) {
            return null;
        }

        return sprintf('%s: got %d, Location "%s"', $label, $status, $location);
    }

    private function findPreflightFailure(
        RouteResolverInterface $routeResolver,
        RouteInterface $route,
        string $path,
    ): ?string {
        $label = sprintf('%s OPTIONS %s', $route->getName() ?? '(unnamed)', $path);

        $routeMismatch = $this->findRouteMismatch($routeResolver, $route, 'OPTIONS', $path, $label);
        if ($routeMismatch !== null) {
            return $routeMismatch;
        }

        $_SESSION = [];
        try {
            $response = $this->getTestApp(false)->handle($this->createRequest($path, 'OPTIONS'));
        } catch (Throwable $exception) {
            return sprintf('%s: threw %s: %s', $label, $exception::class, $exception->getMessage());
        }

        $status = $response->getStatusCode();
        $body = (string)$response->getBody();
        if ($status === 200 && $body === '') {
            return null;
        }

        return sprintf('%s: got %d, body "%s"', $label, $status, $body);
    }
}
