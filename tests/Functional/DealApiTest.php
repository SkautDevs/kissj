<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Application\DateTimeUtils;
use kissj\Deal\Deal;
use kissj\Deal\DealRepository;
use kissj\Deal\DealService;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use LeanMapper\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class DealApiTest extends AppTestCase
{
    private const string ORIGIN = 'https://skautdevs.github.io';

    public function testReadReturnsTheDeal(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'Kormidelnik');
        $token = $this->obtainToken($app, $ist);

        $response = $app->handle($this->createRequest('/v3/deal/' . $token));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['slug' => 'sfh', 'eventName' => $event->readableName, 'name' => 'Kormidelnik', 'isDone' => false],
            $this->decodeJson($response),
        );
        self::assertSame('*', $response->getHeaderLine('Access-Control-Allow-Origin'));
    }

    public function testNameIsAnEmptyStringWhenNothingIsFilledIn(): void
    {
        $app = $this->getTestApp();
        $ist = $this->createParticipantWithRole($app->getContainer(), 'ist', $this->getNavigamusTestEvent($app));
        $ist->nickname = null;
        $ist->firstName = null;
        $ist->lastName = null;
        $this->getService($app, ParticipantRepository::class)->persist($ist);
        $token = $this->obtainToken($app, $ist);

        $response = $app->handle($this->createRequest('/v3/deal/' . $token));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('', $this->decodeJson($response)['name']);
    }

    public function testCompletionMarksTheDealAsDoneOnce(): void
    {
        $app = $this->getTestApp();
        $ist = $this->createPaidIstOnEvent($app, $this->getNavigamusTestEvent($app), 'deal-api-complete');
        $token = $this->obtainToken($app, $ist);

        $response = $app->handle($this->createRequest('/v3/deal/' . $token . '/completion', 'POST'));

        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($this->decodeJson($response)['isDone']);
        $deal = $this->fetchDeal($app, $ist);
        self::assertTrue($deal->isDone);
        self::assertSame('', $deal->data);
        self::assertNotNull($deal->doneAt);

        $this->getService($app, Connection::class)
            ->query('UPDATE deal SET done_at = %s WHERE token = %s', '2027-01-02 03:04:05', $token);
        $secondResponse = $app->handle($this->createRequest('/v3/deal/' . $token . '/completion', 'POST'));

        self::assertSame(200, $secondResponse->getStatusCode());
        self::assertTrue($this->decodeJson($secondResponse)['isDone']);
        self::assertSame('2027-01-02 03:04:05', $this->fetchDoneAt($app, $ist));
    }

    public function testCompletionLeavesAnAdminMarkedDealAsItIs(): void
    {
        $app = $this->getTestApp();
        $ist = $this->createPaidIstOnEvent($app, $this->getNavigamusTestEvent($app), 'deal-api-admin');
        $token = str_repeat('c', 64);
        $this->getService($app, Connection::class)->query(
            'INSERT INTO deal (slug, is_done, done_at, url_address, data, token, participant_id, created_at,'
            . ' updated_at) VALUES (%s, %b, %s, %s, %s, %s, %i, %s, %s)',
            'sfh',
            true,
            '2027-05-01 10:00:00',
            '',
            'by admin',
            $token,
            $ist->id,
            '2026-01-01 00:00:00',
            '2026-01-01 00:00:00',
        );

        $response = $app->handle($this->createRequest('/v3/deal/' . $token . '/completion', 'POST'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('by admin', $this->fetchDeal($app, $ist)->data);
        self::assertSame('2027-05-01 10:00:00', $this->fetchDoneAt($app, $ist));
    }

    public function testTokenWorksWhenTheRoleNoLongerHasTheDealAndAfterTheEvent(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'deal-api-after');
        $token = $this->obtainToken($app, $ist);

        $this->setEventType($app->getContainer(), 'default', $event->slug);
        $readResponse = $app->handle($this->createRequest('/v3/deal/' . $token));
        self::assertSame(200, $readResponse->getStatusCode());

        $this->mutateEventForTest($app->getContainer(), $event, ['endDay' => DateTimeUtils::getDateTime('yesterday')]);
        $laterReadResponse = $app->handle($this->createRequest('/v3/deal/' . $token));
        $completionResponse = $app->handle($this->createRequest('/v3/deal/' . $token . '/completion', 'POST'));

        self::assertSame(200, $laterReadResponse->getStatusCode());
        self::assertSame(200, $completionResponse->getStatusCode());
    }

    #[DataProvider('provideUnknownTokens')]
    public function testUnknownTokenIsRefusedWithCorsHeaders(string $token): void
    {
        $app = $this->getTestApp();
        $ist = $this->createPaidIstOnEvent($app, $this->getNavigamusTestEvent($app), 'deal-api-unknown');
        $this->obtainToken($app, $ist);

        foreach (['GET' => '/v3/deal/' . $token, 'POST' => '/v3/deal/' . $token . '/completion'] as $method => $path) {
            $response = $app->handle($this->createRequest($path, $method)->withHeader('Origin', self::ORIGIN));

            self::assertSame(404, $response->getStatusCode(), $method);
            $body = $this->decodeJson($response);
            self::assertSame('unknownToken', $body['error'], $method);
            self::assertIsString($body['message'], $method);
            self::assertNotSame('', $body['message'], $method);
            self::assertSame('*', $response->getHeaderLine('Access-Control-Allow-Origin'), $method);
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideUnknownTokens(): array
    {
        return [
            'a word' => ['nonsense'],
            'upper case' => [strtoupper(str_repeat('ab', 32))],
            'too short' => [str_repeat('a', 63)],
            'very long' => [str_repeat('a', 500)],
            'well formed but unknown' => [str_repeat('0123456789abcdef', 4)],
        ];
    }

    public function testTokenInUpperCaseIsRefused(): void
    {
        $app = $this->getTestApp();
        $ist = $this->createPaidIstOnEvent($app, $this->getNavigamusTestEvent($app), 'deal-api-upper');
        $token = $this->obtainToken($app, $ist);

        $response = $app->handle($this->createRequest('/v3/deal/' . strtoupper($token)));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('unknownToken', $this->decodeJson($response)['error']);
    }

    public function testPreflightIsAnsweredWithoutTouchingTheDeal(): void
    {
        $app = $this->getTestApp();
        $ist = $this->createPaidIstOnEvent($app, $this->getNavigamusTestEvent($app), 'deal-api-preflight');
        $token = $this->obtainToken($app, $ist);

        $response = $app->handle(
            $this->createRequest('/v3/deal/' . $token . '/completion', 'OPTIONS')
                ->withHeader('Origin', self::ORIGIN)
                ->withHeader('Access-Control-Request-Method', 'POST'),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('*', $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertStringContainsString('POST', $response->getHeaderLine('Access-Control-Allow-Methods'));
        self::assertSame('Content-Type', $response->getHeaderLine('Access-Control-Allow-Headers'));
        self::assertSame('3600', $response->getHeaderLine('Access-Control-Max-Age'));
        self::assertFalse($response->hasHeader('Access-Control-Allow-Credentials'));
        self::assertFalse($this->fetchDeal($app, $ist)->isDone);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function obtainToken(App $app, Participant $participant): string
    {
        return (string)$this->getService($app, DealService::class)->obtainDeal($participant, 'sfh')->token;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function fetchDeal(App $app, Participant $participant): Deal
    {
        $deal = $this->getService($app, DealRepository::class)->findOneForParticipant($participant, 'sfh');
        self::assertNotNull($deal);

        return $deal;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function fetchDoneAt(App $app, Participant $participant): string
    {
        return (string)$this->fetchDeal($app, $participant)->doneAt?->format('Y-m-d H:i:s');
    }
}
