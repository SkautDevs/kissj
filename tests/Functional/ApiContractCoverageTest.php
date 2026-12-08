<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Api\OpenApiGenerator;
use Slim\Interfaces\RouteInterface;
use Symfony\Component\Yaml\Yaml;
use Tests\AppTestCase;

class ApiContractCoverageTest extends AppTestCase
{
    private const string API_PATH_PREFIX = '/v3/';

    private const array HTTP_METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

    public const array FIRST_PARTY_ROUTES = [
        'admin-change-note',
        'admin-approve-json',
        'admin-confirm-payment-json',
        'admin-programme-assign-json',
        'admin-programme-remove-json',
    ];

    public const array PENDING_ROUTES = [
        'deal-catch-data-from-google-form',
        'entry-list',
        'entry',
        'entry-participant-from-web-app',
        'entry-group-from-web-app',
        'leave-participant-from-web-app',
        'leave-group-from-web-app',
        'vendor-bearer-check',
        'vendor-participant-by-tie-code',
        'programme-api-list',
        'programme-api-programme-participants',
        'programme-api-participant-by-session',
        'programme-api-enrol',
        'programme-api-withdraw',
        'participant-api-roles',
        'participant-api-subcamps',
        'device-api-pairing-start',
        'device-api-pairing-poll',
        'device-api-session-revoke',
        'programme-api-image',
        'programme-api-image-thumb',
        'event-stats-api',
    ];

    public function testEveryAppRouteIsAnOperation(): void
    {
        $contract = $this->readContract();
        $failures = [];
        foreach ($this->getDocumentedRoutes() as $route) {
            $pattern = $this->reducePattern($route->getPattern());
            foreach ($this->getHttpMethods($route) as $method) {
                $operation = $contract['paths'][$pattern][strtolower($method)] ?? null;
                if ($operation === null) {
                    $failures[] = sprintf('%s: %s %s is not in the contract', $route->getName(), $method, $pattern);
                } elseif (($operation['operationId'] ?? null) !== $route->getName()) {
                    $failures[] = sprintf('%s: %s %s has another operationId', $route->getName(), $method, $pattern);
                }
            }
        }

        self::assertSame([], $failures, 'routes missing from api/openapi.yaml');
    }

    public function testEveryOperationIsAnAppRoute(): void
    {
        $known = [];
        foreach ($this->getDocumentedRoutes() as $route) {
            foreach ($this->getHttpMethods($route) as $method) {
                $known[] = $method . ' ' . $this->reducePattern($route->getPattern());
            }
        }

        $stale = [];
        foreach ($this->readContract()['paths'] as $path => $operations) {
            foreach (array_intersect(array_keys($operations), self::HTTP_METHODS) as $method) {
                $label = strtoupper((string)$method) . ' ' . $path;
                if (in_array($label, $known, true) === false) {
                    $stale[] = $label;
                }
            }
        }

        self::assertSame([], $stale, 'operations in api/openapi.yaml without an app route');
    }

    public function testListedRoutesExistAndAreNotOperations(): void
    {
        $routeNames = array_map(
            static fn (RouteInterface $route): ?string => $route->getName(),
            $this->getApiRoutes(),
        );
        $listed = [...self::FIRST_PARTY_ROUTES, ...self::PENDING_ROUTES];

        self::assertSame($listed, array_values(array_unique($listed)), 'a route name is listed twice');
        self::assertSame([], array_values(array_diff($listed, $routeNames)), 'listed names are no /v3 route');
        self::assertSame([], array_values(array_intersect($listed, $this->getOperationIds())), 'listed but documented');
    }

    /**
     * @return list<RouteInterface>
     */
    private function getApiRoutes(): array
    {
        return array_values(array_filter(
            $this->getTestApp()->getRouteCollector()->getRoutes(),
            static fn (RouteInterface $route): bool => str_starts_with($route->getPattern(), self::API_PATH_PREFIX),
        ));
    }

    /**
     * @return list<RouteInterface>
     */
    private function getDocumentedRoutes(): array
    {
        return array_values(array_filter(
            $this->getApiRoutes(),
            static fn (RouteInterface $route): bool => in_array(
                $route->getName(),
                [...self::FIRST_PARTY_ROUTES, ...self::PENDING_ROUTES],
                true,
            ) === false,
        ));
    }

    /**
     * @return list<string>
     */
    private function getHttpMethods(RouteInterface $route): array
    {
        return array_values(array_filter(
            $route->getMethods(),
            static fn (string $method): bool => $method !== 'OPTIONS',
        ));
    }

    private function reducePattern(string $pattern): string
    {
        return preg_replace('/\{(\w+):[^}]+\}/', '{$1}', $pattern) ?? $pattern;
    }

    /**
     * @return list<string>
     */
    private function getOperationIds(): array
    {
        $ids = [];
        foreach ($this->readContract()['paths'] as $operations) {
            foreach (array_intersect_key($operations, array_flip(self::HTTP_METHODS)) as $operation) {
                $ids[] = $operation['operationId'] ?? '';
            }
        }

        return $ids;
    }

    /**
     * @return array{paths: array<string, array<string, array{operationId?: string}>>}
     */
    private function readContract(): array
    {
        /** @var array{paths: array<string, array<string, array{operationId?: string}>>} */
        return Yaml::parseFile(OpenApiGenerator::FILE);
    }
}
