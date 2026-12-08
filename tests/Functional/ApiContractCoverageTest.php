<?php

declare(strict_types=1);

namespace Tests\Functional;

use FastRoute\RouteParser\Std;
use kissj\Api\OpenApiGenerator;
use PHPUnit\Framework\Attributes\DataProvider;
use Slim\Interfaces\RouteInterface;
use Symfony\Component\Yaml\Yaml;
use Tests\AppTestCase;

class ApiContractCoverageTest extends AppTestCase
{
    private const string API_PATH_PREFIX = '/v3/';

    private const array HTTP_METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

    private const array FIRST_PARTY_ROUTES = [
        'admin-change-note',
        'admin-approve-json',
        'admin-confirm-payment-json',
        'admin-programme-assign-json',
        'admin-programme-remove-json',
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
            foreach (array_keys($this->getOperations($operations)) as $method) {
                $label = strtoupper((string)$method) . ' ' . $path;
                if (in_array($label, $known, true) === false) {
                    $stale[] = $label;
                }
            }
        }

        self::assertSame([], $stale, 'operations in api/openapi.yaml without an app route');
    }

    #[DataProvider('routePatterns')]
    public function testRoutePatternIsReducedToItsPlaceholderNames(string $pattern, string $expected): void
    {
        self::assertSame($expected, $this->reducePattern($pattern));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function routePatterns(): array
    {
        return [
            'plain placeholder' => ['/v3/entry/code/{entryCode}', '/v3/entry/code/{entryCode}'],
            'placeholder with a regex' => [
                '/v3/programme/{programmeId:[0-9]+}/participants',
                '/v3/programme/{programmeId}/participants',
            ],
            'regex with braces' => [
                '/v3/programme/image/{filename:[a-f0-9]{32}}/thumb',
                '/v3/programme/image/{filename}/thumb',
            ],
        ];
    }

    public function testListedRoutesExistAndAreNotOperations(): void
    {
        $routeNames = array_map(
            static fn (RouteInterface $route): ?string => $route->getName(),
            $this->getApiRoutes(),
        );

        self::assertSame(
            [],
            array_values(array_diff(self::FIRST_PARTY_ROUTES, $routeNames)),
            'listed names are no /v3 route',
        );
        self::assertSame(
            [],
            array_values(array_intersect(self::FIRST_PARTY_ROUTES, $this->getOperationIds())),
            'listed but documented',
        );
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
                self::FIRST_PARTY_ROUTES,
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
        return preg_replace('~' . Std::VARIABLE_REGEX . '~x', '{$1}', $pattern) ?? $pattern;
    }

    /**
     * @param array<string, array{operationId?: string}> $pathItem
     * @return array<string, array{operationId?: string}>
     */
    private function getOperations(array $pathItem): array
    {
        return array_intersect_key($pathItem, array_flip(self::HTTP_METHODS));
    }

    /**
     * @return list<string>
     */
    private function getOperationIds(): array
    {
        $ids = [];
        foreach ($this->readContract()['paths'] as $operations) {
            foreach ($this->getOperations($operations) as $operation) {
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
