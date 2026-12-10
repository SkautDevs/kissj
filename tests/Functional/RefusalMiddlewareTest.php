<?php

declare(strict_types=1);

namespace Tests\Functional;

use Exception;
use kissj\Authorization\RefusalException;
use kissj\Event\EventRepository;
use kissj\FlashMessages\FlashMessagesBySession;
use kissj\Middleware\ApiRefusalMiddleware;
use kissj\Middleware\WebRefusalMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Tests\AppTestCase;
use Tests\Support\TestRefusal;

class RefusalMiddlewareTest extends AppTestCase
{
    public function testWebPresenterFlashesAndRedirectsToLanding(): void
    {
        $app = $this->getTestApp();
        $event = $this->getService($app, EventRepository::class)->get(1);

        $response = $this->getService($app, WebRefusalMiddleware::class)->process(
            $this->createRoutedUserRequest($app, $event, null),
            $this->createThrowingHandler(new RefusalException(TestRefusal::Blocked)),
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertSame($this->urlFor($app, 'landing', $event), $response->getHeaderLine('Location'));
        self::assertSame(
            [['type' => 'error', 'message' => $this->translate($app, 'flash.error.transferFailed')]],
            $this->getService($app, FlashMessagesBySession::class)->dumpMessagesIntoArray(),
        );
    }

    public function testWebPresenterPassesTranslationParameters(): void
    {
        $app = $this->getTestApp();
        $event = $this->getService($app, EventRepository::class)->get(1);

        $this->getService($app, WebRefusalMiddleware::class)->process(
            $this->createRoutedUserRequest($app, $event, null),
            $this->createThrowingHandler(new RefusalException(TestRefusal::RoleChanged, ['%role%' => 'IST'])),
        );

        $flashed = $this->flashed($app);
        self::assertCount(1, $flashed);
        self::assertStringContainsString('IST', $flashed[0]);
        self::assertStringNotContainsString('%role%', $flashed[0]);
    }

    public function testWebPresenterRedirectsToEventListWithoutEvent(): void
    {
        $app = $this->getTestApp();
        $event = $this->getService($app, EventRepository::class)->get(1);

        $response = $this->getService($app, WebRefusalMiddleware::class)->process(
            $this->createRoutedUserRequest($app, $event, null)->withoutAttribute('event'),
            $this->createThrowingHandler(new RefusalException(TestRefusal::Blocked)),
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertSame(
            $app->getRouteCollector()->getRouteParser()->urlFor('eventList'),
            $response->getHeaderLine('Location'),
        );
    }

    public function testApiPresenterAnswersWithCodeMessageAndStatus(): void
    {
        $app = $this->getTestApp();
        $event = $this->getService($app, EventRepository::class)->get(1);

        $response = $this->getService($app, ApiRefusalMiddleware::class)->process(
            $this->createRoutedUserRequest($app, $event, null),
            $this->createThrowingHandler(new RefusalException(TestRefusal::Blocked)),
        );

        self::assertSame(409, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(
            ['error' => 'blocked', 'message' => $this->translate($app, 'flash.error.transferFailed')],
            $this->decodeJson($response),
        );
    }

    public function testApiPresenterPassesTranslationParametersAndStatus(): void
    {
        $app = $this->getTestApp();
        $event = $this->getService($app, EventRepository::class)->get(1);

        $response = $this->getService($app, ApiRefusalMiddleware::class)->process(
            $this->createRoutedUserRequest($app, $event, null),
            $this->createThrowingHandler(new RefusalException(TestRefusal::RoleChanged, ['%role%' => 'IST'])),
        );

        self::assertSame(403, $response->getStatusCode());
        $body = $this->decodeJson($response);
        self::assertSame('roleChanged', $body['error']);
        self::assertIsString($body['message']);
        self::assertStringContainsString('IST', $body['message']);
    }

    public function testPresentersLetOtherExceptionsThrough(): void
    {
        $app = $this->getTestApp();
        $event = $this->getService($app, EventRepository::class)->get(1);
        $request = $this->createRoutedUserRequest($app, $event, null);
        $exception = new RuntimeException('boom');
        $handler = $this->createThrowingHandler($exception);

        $presenters = [
            $this->getService($app, WebRefusalMiddleware::class),
            $this->getService($app, ApiRefusalMiddleware::class),
        ];
        foreach ($presenters as $presenter) {
            try {
                $presenter->process($request, $handler);
                self::fail('The exception was swallowed.');
            } catch (RuntimeException $thrown) {
                self::assertSame($exception, $thrown);
            }
        }
    }

    private function createThrowingHandler(Exception $exception): RequestHandlerInterface
    {
        return new readonly class ($exception) implements RequestHandlerInterface {
            public function __construct(private Exception $exception)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw $this->exception;
            }
        };
    }
}
