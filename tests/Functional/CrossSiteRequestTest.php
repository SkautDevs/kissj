<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Participant\ParticipantRepository;
use kissj\User\UserRepository;
use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UriInterface;
use Slim\App;
use Slim\Psr7\Factory\UriFactory;
use Tests\AppTestCase;

class CrossSiteRequestTest extends AppTestCase
{
    private const string REFUSAL_LOG = 'Cross-site request refused';
    private const string LOGIN_PATH = '/v2/event/test-event-slug/login';

    public function testCrossSitePostIsRefused(): void
    {
        $this->expectLog(Level::Warning, self::REFUSAL_LOG);
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $email = $this->uniqueEmail();

        $response = $app->handle(
            $this->createLoginRequest($email)
                ->withHeader('Sec-Fetch-Site', 'cross-site')
                ->withHeader('Origin', 'https://evil.example'),
        );

        $this->assertRedirectedToLanding($app, $event, $response);
        self::assertContains($this->translate($app, 'flash.error.crossSiteRequest'), $this->flashed($app));
        self::assertNull($this->getService($app, UserRepository::class)->findOneBy(['email' => $email]));
        $expectedContext = [
            'route' => 'sendLoginEmail',
            'secFetchSite' => 'cross-site',
            'origin' => 'https://evil.example',
        ];
        $contexts = $this->getLoggedContexts(self::REFUSAL_LOG);
        self::assertCount(1, $contexts);
        self::assertSame($expectedContext, array_intersect_key($contexts[0], $expectedContext));
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('refusedHeadersProvider')]
    public function testRefusedPosts(array $headers): void
    {
        $this->expectLog(Level::Warning, self::REFUSAL_LOG);
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $email = $this->uniqueEmail();

        $response = $app->handle($this->withHeaders($this->createLoginRequest($email), $headers));

        $this->assertRedirectedToLanding($app, $event, $response);
        self::assertNull($this->getService($app, UserRepository::class)->findOneBy(['email' => $email]));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function refusedHeadersProvider(): iterable
    {
        yield 'same-site' => [['Sec-Fetch-Site' => 'same-site']];
        yield 'cross-site with matching origin' => [[
            'Sec-Fetch-Site' => 'cross-site',
            'Host' => 'kissj.test',
            'Origin' => 'https://kissj.test',
        ]];
        yield 'other origin' => [['Host' => 'kissj.test', 'Origin' => 'https://evil.example']];
        yield 'null origin' => [['Host' => 'kissj.test', 'Origin' => 'null']];
        yield 'garbage origin' => [['Host' => 'kissj.test', 'Origin' => 'garbage']];
        yield 'empty origin' => [['Host' => 'kissj.test', 'Origin' => '']];
        yield 'origin with host as prefix' => [['Host' => 'kissj.test', 'Origin' => 'https://kissj.test.evil.example']];
        yield 'origin without request host' => [['Origin' => 'https://kissj.test']];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('passingHeadersProvider')]
    public function testPassingPosts(array $headers): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);

        $response = $app->handle($this->withHeaders($this->createLoginRequest($this->uniqueEmail()), $headers));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame($this->urlFor($app, 'loginAfterLinkSent', $event), $response->getHeaderLine('Location'));
        self::assertSame([], $this->getLoggedContexts(self::REFUSAL_LOG));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function passingHeadersProvider(): iterable
    {
        yield 'no headers' => [[]];
        yield 'same-origin' => [['Sec-Fetch-Site' => 'same-origin']];
        yield 'none' => [['Sec-Fetch-Site' => 'none']];
        yield 'same-origin wins over origin' => [[
            'Sec-Fetch-Site' => 'same-origin',
            'Host' => 'kissj.test',
            'Origin' => 'https://evil.example',
        ]];
        yield 'matching origin' => [['Host' => 'kissj.test', 'Origin' => 'https://kissj.test']];
        yield 'matching origin in other case' => [['Host' => 'kissj.test', 'Origin' => 'https://KISSJ.test']];
        yield 'matching origin on dev port' => [['Host' => 'localhost:8080', 'Origin' => 'http://localhost:8080']];
        yield 'matching ipv6 origin' => [['Host' => '[::1]:8080', 'Origin' => 'http://[::1]:8080']];
        yield 'origin with other port' => [['Host' => 'kissj.test', 'Origin' => 'https://kissj.test:8443']];
    }

    public function testCrossSiteGetPasses(): void
    {
        $app = $this->getTestApp();

        $response = $app->handle(
            $this->createRequest(self::LOGIN_PATH)->withHeader('Sec-Fetch-Site', 'cross-site'),
        );

        self::assertSame(200, $response->getStatusCode());
    }

    public function testCrossSitePostToUnknownEventRedirectsToEventList(): void
    {
        $this->expectLog(Level::Warning, self::REFUSAL_LOG);
        $app = $this->getTestApp();

        $response = $app->handle(
            $this->createRequest('/v2/event/no-such-event/login', 'POST', ['email' => $this->uniqueEmail()])
                ->withHeader('Sec-Fetch-Site', 'cross-site'),
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/v2/kissj/events', $response->getHeaderLine('Location'));
    }

    public function testCrossSitePostFromSkautisIsNotRefused(): void
    {
        $app = $this->getTestApp();

        $response = $app->handle(
            $this->createRequest('/v2/kissj/skautisRedirect', 'POST')
                ->withQueryParams(['ReturnUrl' => 'test-event-slug'])
                ->withHeader('Sec-Fetch-Site', 'cross-site'),
        );

        self::assertSame(302, $response->getStatusCode());
        $flashed = $this->flashed($app);
        self::assertContains($this->translate($app, 'flash.error.skautisUserNotLoggedIn'), $flashed);
        self::assertNotContains($this->translate($app, 'flash.error.crossSiteRequest'), $flashed);
    }

    public function testCrossSitePostToAdminApiGetsJsonRefusal(): void
    {
        $this->expectLog(Level::Warning, self::REFUSAL_LOG);
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $participantId = $this->createParticipantWithNote($app, $event);
        $app = $this->loginAdminForEvent($app, $event);

        $response = $app->handle(
            $this->createAdminNoteRequest($event, $participantId)->withHeader('Sec-Fetch-Site', 'cross-site'),
        );

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(
            ['error' => 'crossSiteRequest', 'message' => $this->translate($app, 'flash.error.crossSiteRequest')],
            $this->decodeJson($response),
        );
        self::assertSame('original note', $this->reloadAdminNote($app, $event, $participantId));
        self::assertSame([], $_SESSION['flashMessages'] ?? []);
    }

    public function testSameOriginPostToAdminApiPasses(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestEvent($app);
        $participantId = $this->createParticipantWithNote($app, $event);
        $app = $this->loginAdminForEvent($app, $event);

        $response = $app->handle(
            $this->createAdminNoteRequest($event, $participantId)->withHeader('Sec-Fetch-Site', 'same-origin'),
        );

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('changed', $this->reloadAdminNote($app, $event, $participantId));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function getTestEvent(App $app): Event
    {
        return $this->getService($app, EventRepository::class)->getOneBy(['slug' => 'test-event-slug']);
    }

    private function uniqueEmail(): string
    {
        return 'cross-site-' . bin2hex(random_bytes(6)) . '@example.com';
    }

    private function createLoginRequest(string $email): ServerRequestInterface
    {
        return $this->createRequest(self::LOGIN_PATH, 'POST', ['email' => $email]);
    }

    /**
     * @param array<string, string> $headers
     */
    private function withHeaders(ServerRequestInterface $request, array $headers): ServerRequestInterface
    {
        foreach ($headers as $name => $value) {
            $request = $name === 'Host'
                ? $request->withUri($this->createUriWithHost($value))
                : $request->withHeader($name, $value);
        }

        return $request;
    }

    private function createUriWithHost(string $host): UriInterface
    {
        return new UriFactory()->createUri('http://' . $host . self::LOGIN_PATH);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createParticipantWithNote(App $app, Event $event): int
    {
        $participant = $this->createParticipantWithRole($app->getContainer(), 'ist', $event);
        $participant->adminNote = 'original note';
        $this->getService($app, ParticipantRepository::class)->persist($participant);

        return $participant->id;
    }

    private function createAdminNoteRequest(Event $event, int $participantId): ServerRequestInterface
    {
        return $this->createRequest(
            '/v3/event/' . $event->slug . '/admin/' . $participantId . '/adminNote',
            'POST',
            ['adminNote' => 'changed'],
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function reloadAdminNote(App $app, Event $event, int $participantId): string
    {
        return $this->getService($app, ParticipantRepository::class)
            ->getParticipantById($participantId, $event)
            ->adminNote;
    }
}
