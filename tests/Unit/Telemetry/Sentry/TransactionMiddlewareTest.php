<?php

declare(strict_types=1);

namespace Tests\Unit\Telemetry\Sentry;

use kissj\Telemetry\Sentry\TransactionMiddleware;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\State\Hub;
use Sentry\State\HubInterface;
use Sentry\Tracing\DynamicSamplingContext;
use Sentry\Tracing\TransactionContext;
use Sentry\Tracing\TransactionMetadata;
use Slim\Exception\HttpMethodNotAllowedException;
use Slim\Exception\HttpNotFoundException;
use Slim\Interfaces\RouteInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Routing\RouteContext;
use Throwable;

class TransactionMiddlewareTest extends TestCase
{
    private HubInterface $previousHub;

    protected function setUp(): void
    {
        $this->previousHub = SentrySdk::getCurrentHub();
    }

    protected function tearDown(): void
    {
        SentrySdk::setCurrentHub($this->previousHub);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function pathProvider(): array
    {
        return [
            'image' => [
                '/v3/programme/image/0123456789abcdef0123456789abcdef',
                'GET /v3/programme/image/{file}',
            ],
            'thumb' => [
                '/v3/programme/image/0123456789abcdef0123456789abcdef/thumb',
                'GET /v3/programme/image/{file}/thumb',
            ],
            'numeric id' => [
                '/v2/event/slug/admin/programmes/42/edit',
                'GET /v2/event/slug/admin/programmes/{id}/edit',
            ],
            'too short hex' => [
                '/v3/programme/image/0123456789abcdef0123456789abcde',
                'GET /v3/programme/image/0123456789abcdef0123456789abcde',
            ],
            'too long hex' => [
                '/v3/programme/image/0123456789abcdef0123456789abcdef0',
                'GET /v3/programme/image/0123456789abcdef0123456789abcdef0',
            ],
            'uppercase hex' => [
                '/v3/programme/image/0123456789ABCDEF0123456789ABCDEF',
                'GET /v3/programme/image/0123456789ABCDEF0123456789ABCDEF',
            ],
            'non hex letters' => [
                '/v3/programme/image/0123456789abcdef0123456789abcdez',
                'GET /v3/programme/image/0123456789abcdef0123456789abcdez',
            ],
            'all digits win' => [
                '/v3/programme/image/01234567890123456789012345678901',
                'GET /v3/programme/image/{id}',
            ],
        ];
    }

    #[DataProvider('pathProvider')]
    public function testTransactionNameGroupsVariableSegments(string $path, string $expectedName): void
    {
        self::assertSame($expectedName, $this->nameTransaction('GET', $path));
    }

    public function testTransactionNameGroupsTheDealToken(): void
    {
        $token = str_repeat('0123456789abcdef', 4);

        self::assertSame('GET /v3/deal/{token}', $this->nameTransaction('GET', '/v3/deal/' . $token));
        self::assertSame(
            'POST /v3/deal/{token}/completion',
            $this->nameTransaction('POST', '/v3/deal/' . $token . '/completion'),
        );
    }

    public function testEntryCodeIsInNeitherTheTransactionNameNorTheTraceHeader(): void
    {
        $sentEvent = $this->processReturning('POST', '/v3/entry/code/0b1c7a52-6f0e-4c58-9d3e-2a4b8c1d9e77');

        $expectedName = 'POST /v3/entry/code/{entryCode}';
        self::assertSame($expectedName, $sentEvent->getTransaction());
        $samplingContext = $sentEvent->getSdkMetadata('dynamic_sampling_context');
        self::assertInstanceOf(DynamicSamplingContext::class, $samplingContext);
        self::assertSame($expectedName, $samplingContext->get('transaction'));
    }

    public function testUnmatchedNotFoundIsSentAsUnmatchedRoute(): void
    {
        $request = $this->createRequest('/wp-login.php');

        $sentEvent = $this->processThrowing($request, new HttpNotFoundException($request));

        self::assertSame('unmatched route', $sentEvent->getTransaction());
        self::assertSame('not_found', $sentEvent->getContexts()['trace']['status']);
        self::assertSame('custom', $this->getTransactionSource($sentEvent));
    }

    public function testUnmatchedMethodNotAllowedIsSentAsUnmatchedRoute(): void
    {
        $request = $this->createRequest('/v2/landing');

        $sentEvent = $this->processThrowing($request, new HttpMethodNotAllowedException($request));

        self::assertSame('unmatched route', $sentEvent->getTransaction());
        self::assertSame('invalid_argument', $sentEvent->getContexts()['trace']['status']);
        self::assertSame('custom', $this->getTransactionSource($sentEvent));
    }

    public function testNotFoundInsideAMatchedRouteKeepsTheRouteName(): void
    {
        $request = $this->createRequest('/v2/event/slug/admin/programmes/42/edit')
            ->withAttribute(RouteContext::ROUTE, self::createStub(RouteInterface::class));

        $sentEvent = $this->processThrowing($request, new HttpNotFoundException($request));

        self::assertSame('GET /v2/event/slug/admin/programmes/{id}/edit', $sentEvent->getTransaction());
        self::assertSame('not_found', $sentEvent->getContexts()['trace']['status']);
        self::assertSame('route', $this->getTransactionSource($sentEvent));
    }

    public function testOtherExceptionIsSentAsInternalError(): void
    {
        $sentEvent = $this->processThrowing(
            $this->createRequest('/v2/event/slug/boom'),
            new RuntimeException('boom'),
        );

        self::assertSame('GET /v2/event/slug/boom', $sentEvent->getTransaction());
        self::assertSame('internal_error', $sentEvent->getContexts()['trace']['status']);
        self::assertSame('route', $this->getTransactionSource($sentEvent));
    }

    public function testFinishCurrentSendsTheTransactionWithItsStatus(): void
    {
        $transport = $this->useRecordingHub();
        $this->startTransaction('GET /v2/event/x/boom');

        TransactionMiddleware::finishCurrent(500);

        $sentEvent = $transport->sentEvent;
        self::assertInstanceOf(Event::class, $sentEvent);
        self::assertSame('GET /v2/event/x/boom', $sentEvent->getTransaction());
        self::assertSame('internal_error', $sentEvent->getContexts()['trace']['status']);
    }

    public function testFinishCurrentWithoutATransactionSendsNothing(): void
    {
        $transport = $this->useRecordingHub();

        TransactionMiddleware::finishCurrent(500);

        self::assertNull($transport->sentEvent);
    }

    private function useRecordingHub(): RecordingTransport
    {
        $transport = new RecordingTransport();
        $client = ClientBuilder::create([
            'dsn' => 'https://public@example.com/1',
            'traces_sample_rate' => 1.0,
            'default_integrations' => false,
        ])->setTransport($transport)->getClient();
        SentrySdk::setCurrentHub(new Hub($client));

        return $transport;
    }

    private function startTransaction(string $name): void
    {
        $hub = SentrySdk::getCurrentHub();
        $hub->setSpan($hub->startTransaction(
            (new TransactionContext())->setName($name)->setOp('http.server'),
        ));
    }

    private function createRequest(string $path): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', 'http://kissj.net' . $path);
    }

    private function processThrowing(ServerRequestInterface $request, Throwable $throwable): Event
    {
        $transport = $this->useRecordingHub();

        $caught = null;
        try {
            (new TransactionMiddleware())->process(
                $request,
                new readonly class ($throwable) implements RequestHandlerInterface {
                    public function __construct(private Throwable $throwable)
                    {
                    }

                    public function handle(ServerRequestInterface $request): ResponseInterface
                    {
                        throw $this->throwable;
                    }
                },
            );
        } catch (Throwable $e) {
            $caught = $e;
        }

        self::assertSame($throwable, $caught);

        $sentEvent = $transport->sentEvent;
        self::assertInstanceOf(Event::class, $sentEvent);

        return $sentEvent;
    }

    private function getTransactionSource(Event $event): string
    {
        $metadata = $event->getSdkMetadata('transaction_metadata');
        self::assertInstanceOf(TransactionMetadata::class, $metadata);

        return (string) $metadata->getSource();
    }

    private function nameTransaction(string $method, string $path): ?string
    {
        return $this->processReturning($method, $path)->getTransaction();
    }

    private function processReturning(string $method, string $path): Event
    {
        $transport = $this->useRecordingHub();

        (new TransactionMiddleware())->process(
            (new ServerRequestFactory())->createServerRequest($method, 'http://kissj.net' . $path),
            new class () implements RequestHandlerInterface {
                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    return (new ResponseFactory())->createResponse(200);
                }
            },
        );

        $sentEvent = $transport->sentEvent;
        self::assertInstanceOf(Event::class, $sentEvent);

        return $sentEvent;
    }
}
