<?php

declare(strict_types=1);

namespace Tests\Functional;

use ArrayObject;
use DI\Container;
use kissj\Api\OpenApiGenerator;
use kissj\ApiClient\AcceptsApiClients;
use kissj\ApiClient\ApiClientType;
use kissj\Middleware\ApiClientMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionMethod;
use Slim\Interfaces\RouteInterface;
use Slim\Psr7\Response;
use Slim\Routing\RouteContext;
use Symfony\Component\Yaml\Yaml;
use Tests\AppTestCase;
use Throwable;

class ApiClientAttributeTest extends AppTestCase
{
    private const string API_PATH_PREFIX = '/v3/';

    public function testEveryRouteBehindApiClientMiddlewareAcceptsAClientType(): void
    {
        /** @var ArrayObject<string, RouteInterface> $reachedRoutes */
        $reachedRoutes = new ArrayObject();
        foreach ($this->getApiRoutes() as $route) {
            $path = $this->fillPlaceholders($route->getPattern());
            foreach ($route->getMethods() as $method) {
                if ($method === 'OPTIONS') {
                    continue;
                }

                $app = $this->getTestApp(false);
                $container = $app->getContainer();
                self::assertInstanceOf(Container::class, $container);
                $container->set(ApiClientMiddleware::class, $this->createRecordingMiddleware($reachedRoutes));
                $_SESSION = [];
                try {
                    $app->handle($this->createRequest($path, $method));
                } catch (Throwable) {
                }
            }
        }

        $unattributed = [];
        foreach ($reachedRoutes as $name => $route) {
            if ($this->getAcceptedTypes($route) === []) {
                $unattributed[] = $name;
            }
        }

        self::assertSame([], $unattributed, 'route behind ApiClientMiddleware without #[AcceptsApiClients]');
        self::assertGreaterThanOrEqual(17, count($reachedRoutes), 'too few routes reached the middleware');
    }

    public function testContractSecurityListsTheKeysOfTheAcceptedTypes(): void
    {
        $operations = $this->getOperationsById();
        $failures = [];
        $checkedCount = 0;
        foreach ($this->getApiRoutes() as $route) {
            $operation = $operations[$route->getName() ?? ''] ?? null;
            if ($operation === null) {
                continue;
            }

            $checkedCount++;
            $expected = array_map($this->getScheme(...), $this->getAcceptedTypes($route));
            $documented = $this->getKeySchemes($operation);
            sort($expected);
            if ($documented !== $expected) {
                $failures[] = sprintf(
                    '%s: contract lists [%s], attribute accepts [%s]',
                    $route->getName(),
                    implode(', ', $documented),
                    implode(', ', $expected),
                );
            }
        }

        self::assertSame([], $failures, 'contract security differs from #[AcceptsApiClients]');
        self::assertGreaterThanOrEqual(20, $checkedCount, 'too few operations checked');
    }

    private function getScheme(ApiClientType $type): string
    {
        return match ($type) {
            ApiClientType::Entry => 'entryKey',
            ApiClientType::Security => 'securityKey',
            ApiClientType::Medical => 'medicalKey',
            ApiClientType::Event => 'eventKey',
        };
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
     * @return list<ApiClientType>
     */
    private function getAcceptedTypes(RouteInterface $route): array
    {
        $callable = $route->getCallable();
        if (is_string($callable) === false) {
            return [];
        }

        $method = ReflectionMethod::createFromMethodName($callable);
        $attribute = $method->getAttributes(AcceptsApiClients::class)[0] ?? null;

        return $attribute?->newInstance()->types ?? [];
    }

    /**
     * @param ArrayObject<string, RouteInterface> $reachedRoutes
     */
    private function createRecordingMiddleware(ArrayObject $reachedRoutes): MiddlewareInterface
    {
        return new class ($reachedRoutes) implements MiddlewareInterface {
            /**
             * @param ArrayObject<string, RouteInterface> $reachedRoutes
             */
            public function __construct(
                private readonly ArrayObject $reachedRoutes,
            ) {
            }

            public function process(
                ServerRequestInterface $request,
                RequestHandlerInterface $handler,
            ): ResponseInterface {
                $route = RouteContext::fromRequest($request)->getRoute();
                if ($route !== null) {
                    $this->reachedRoutes[$route->getName() ?? $route->getPattern()] = $route;
                }

                return (new Response())->withStatus(401);
            }
        };
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function getOperationsById(): array
    {
        /** @var array{paths: array<string, array<string, mixed>>} $contract */
        $contract = Yaml::parseFile(OpenApiGenerator::FILE);
        $operations = [];
        foreach ($contract['paths'] as $pathItem) {
            foreach ($pathItem as $operation) {
                if (is_array($operation) === false) {
                    continue;
                }

                $operationId = $operation['operationId'] ?? null;
                if (is_string($operationId)) {
                    /** @var array<string, mixed> $operation */
                    $operations[$operationId] = $operation;
                }
            }
        }

        return $operations;
    }

    /**
     * @param array<string, mixed> $operation
     * @return list<string>
     */
    private function getKeySchemes(array $operation): array
    {
        $schemes = [];
        $requirements = $operation['security'] ?? [];
        self::assertIsArray($requirements);
        foreach ($requirements as $requirement) {
            self::assertIsArray($requirement);
            foreach (array_keys($requirement) as $scheme) {
                if (is_string($scheme) && str_ends_with($scheme, 'Key')) {
                    $schemes[] = $scheme;
                }
            }
        }
        $schemes = array_values(array_unique($schemes));
        sort($schemes);

        return $schemes;
    }
}
