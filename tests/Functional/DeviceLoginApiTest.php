<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Device\DeviceLoginService;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Slim\App;
use Tests\AppTestCase;

class DeviceLoginApiTest extends AppTestCase
{
    private const string EVENT_SLUG = 'test-event-slug';
    private const string OTHER_EVENT_SLUG = 'device-login-api-other-event';
    private const string API_KEY = 'device-login-api-key';
    private const string OTHER_API_KEY = 'device-login-api-other-key';
    private const string PATH = '/v3/device/login/exchange';

    public function testExchangeAnswersApprovedWithAWorkingSession(): void
    {
        $app = $this->getTestApp();

        $response = $this->exchange($app, ['loginToken' => $this->createLoginToken($app)]);

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeJson($response);
        self::assertSame(['status', 'sessionToken', 'expiresAt'], array_keys($body));
        self::assertSame('approved', $body['status']);
        self::assertIsString($body['sessionToken']);
        $session = $app->handle(
            $this->createApiRequest('/v3/programme/participant/session', self::API_KEY)
                ->withHeader('X-Kissj-Device-Session', $body['sessionToken']),
        );
        self::assertSame(200, $session->getStatusCode());
    }

    public function testASecondExchangeIsExpired(): void
    {
        $app = $this->getTestApp();
        $loginToken = $this->createLoginToken($app);
        $this->exchange($app, ['loginToken' => $loginToken]);

        $second = $this->exchange($app, ['loginToken' => $loginToken]);

        self::assertSame(200, $second->getStatusCode());
        self::assertSame('{"status":"expired"}', (string)$second->getBody());
    }

    public function testAnUnknownTokenIsExpired(): void
    {
        $app = $this->getTestApp();
        $this->createLoginToken($app);

        $response = $this->exchange($app, ['loginToken' => str_repeat('0', 64)]);

        self::assertSame('{"status":"expired"}', (string)$response->getBody());
    }

    #[DataProvider('malformedBodies')]
    public function testAMalformedTokenIs400(string $body): void
    {
        $app = $this->getTestApp();
        $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $request = $this->createApiRequest(self::PATH, self::API_KEY, 'POST');
        $request->getBody()->write($body);

        $response = $app->handle($request);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('Invalid loginToken', (string)$response->getBody());
        self::assertSame('text/plain', $response->getHeaderLine('Content-Type'));
    }

    /** @return array<string, array{string}> */
    public static function malformedBodies(): array
    {
        return [
            'no body' => [''],
            'broken JSON' => ['{"loginToken":"' . str_repeat('a', 64) . '"'],
            'no key' => ['{}'],
            '63 hex' => ['{"loginToken":"' . str_repeat('a', 63) . '"}'],
            'upper case' => ['{"loginToken":"' . str_repeat('A', 64) . '"}'],
            'trailing line feed' => ['{"loginToken":"' . str_repeat('a', 64) . '\n"}'],
            'a number' => ['{"loginToken":5}'],
        ];
    }

    public function testMissingKeyIs401(): void
    {
        $app = $this->getTestApp();
        $loginToken = $this->createLoginToken($app);
        $request = $this->createRequest(self::PATH, 'POST');
        $request->getBody()->write(json_encode(['loginToken' => $loginToken], JSON_THROW_ON_ERROR));

        $response = $app->handle($request);

        self::assertSame(401, $response->getStatusCode());
        self::assertStringNotContainsString($loginToken, (string)$response->getBody());
        self::assertSame(
            'approved',
            $this->decodeJson($this->exchange($app, ['loginToken' => $loginToken]))['status'],
        );
    }

    public function testATokenOfAnotherEventsKeyIsExpired(): void
    {
        $app = $this->getTestApp();
        $loginToken = $this->createLoginToken($app);
        $this->getTypedTestEvent($app, 'default', self::OTHER_EVENT_SLUG);
        $this->authorizeEventForApi($app, self::OTHER_EVENT_SLUG, self::OTHER_API_KEY);

        $response = $this->exchange($app, ['loginToken' => $loginToken], self::OTHER_API_KEY);

        self::assertSame('{"status":"expired"}', (string)$response->getBody());
    }

    public function testNoLogRecordCarriesTheToken(): void
    {
        $app = $this->getTestApp();
        $loginToken = $this->createLoginToken($app);

        $this->exchange($app, ['loginToken' => $loginToken]);
        $this->exchange($app, ['loginToken' => $loginToken]);

        $records = $this->getTestLogHandler()->getRecords();
        self::assertNotSame([], $records);
        foreach ($records as $record) {
            self::assertStringNotContainsString($loginToken, json_encode($record->toArray(), JSON_THROW_ON_ERROR));
        }
    }

    /**
     * @param App<ContainerInterface> $app
     * @param array<string, string> $body
     */
    private function exchange(App $app, array $body, string $apiKey = self::API_KEY): Response
    {
        $request = $this->createApiRequest(self::PATH, $apiKey, 'POST');
        $request->getBody()->write(json_encode($body, JSON_THROW_ON_ERROR));

        return $app->handle($request);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createLoginToken(App $app): string
    {
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);

        return $this->getService($app, DeviceLoginService::class)
            ->create($this->createPaidIstOnEvent($app, $event, 'Login'));
    }
}
