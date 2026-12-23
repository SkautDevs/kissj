<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\ApiClient\ApiClientType;
use kissj\Application\DateTimeUtils;
use kissj\Device\DeviceLoginTokenRepository;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Participant\Participant;
use kissj\User\UserRepository;
use kissj\User\UserStatus;
use Monolog\Level;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Exception\HttpNotFoundException;
use Tests\AppTestCase;

class DeviceLoginWebTest extends AppTestCase
{
    private const string EVENT_SLUG = 'test-event-slug';
    private const string API_KEY = 'device-login-web-key';
    private const string LOGIN_PATH = '/v2/event/test-event-slug/participant/appLogin';
    private const string FORM_ACTION = 'action="' . self::LOGIN_PATH . '"';
    private const string LINK_PATTERN
        = '#<a [^>]*href="(https://app\.example/test-event-slug/prihlaseni\?kod=([0-9a-f]{64}))"[^>]*>([^<]*)</a>#';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setEnv('EVENT_APP_URL', 'https://app.example');
    }

    public function testThePairingCardOffersTheQrLogin(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app);

        $card = $this->cardBody($this->renderDashboardBody($participant), 'devicePairing');

        self::assertStringContainsString(self::FORM_ACTION, $card);
        self::assertStringContainsString('value="Přihlásit telefon QR kódem"', $card);
        self::assertStringContainsString(
            'Nebo telefon přihlas rovnou: vytvoř si jednorázový QR kód a naskenuj ho telefonem.',
            $card,
        );
    }

    public function testTheQrLoginStaysOfferedWithAConnectedDevice(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app);
        $this->createDeviceSession($app, $participant);

        $card = $this->cardBody($this->renderDashboardBody($participant), 'devicePairing');

        self::assertStringContainsString('<details', $card);
        self::assertSame(1, substr_count($card, self::FORM_ACTION));
    }

    public function testNoQrLoginWithoutAnAppAddress(): void
    {
        $this->setEnv('EVENT_APP_URL', '');
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app);

        $card = $this->cardBody($this->renderDashboardBody($participant), 'devicePairing');

        self::assertStringNotContainsString('appLogin', $card);
        $this->assertCreatingALoginIsNotFound($app, $participant);
    }

    public function testCreatingALoginShowsItsAddressAsQrAndButton(): void
    {
        $app = $this->getTestApp();

        $response = $this->createLogin($this->createLoginParticipant($app));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('no-store', $response->getHeaderLine('Cache-Control'));
        $body = (string)$response->getBody();
        self::assertSame(1, preg_match(self::LINK_PATTERN, $body, $link));
        self::assertSame('Otevřít v appce', trim($link[3]));
        self::assertMatchesRegularExpression(
            '#<img src="data:image/png;base64,[^"]+" alt="QR kód pro přihlášení telefonu">#',
            $body,
        );
        self::assertStringContainsString('Přihlášení do aplikace akce', $body);
        self::assertStringContainsString(
            'Naskenuj kód telefonem. Když tohle čteš na telefonu, klepni na tlačítko.',
            $body,
        );
        self::assertStringContainsString('Kód platí 5 minut a jde použít jen jednou.', $body);
        self::assertStringContainsString('Zpět na přehled', $body);
        self::assertStringContainsString('href="/v2/event/test-event-slug/participant/dashboard"', $body);
    }

    public function testTheTokenIsNowhereButInTheAddressAndTheQr(): void
    {
        $app = $this->getTestApp();

        $response = $this->createLogin($this->createLoginParticipant($app));

        $loginToken = $this->shownToken($response);
        self::assertSame(1, substr_count((string)$response->getBody(), $loginToken));
        self::assertStringNotContainsString($loginToken, json_encode($response->getHeaders(), JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($loginToken, json_encode($_SESSION, JSON_THROW_ON_ERROR));
        foreach ($this->getTestLogHandler()->getRecords() as $record) {
            self::assertStringNotContainsString($loginToken, json_encode($record->toArray(), JSON_THROW_ON_ERROR));
        }
    }

    public function testThePageLetsTheBrowserShowTheQr(): void
    {
        $app = $this->getTestApp();

        $response = $this->createLogin($this->createLoginParticipant($app));

        self::assertStringContainsString(
            "img-src 'self' https://is.skaut.cz/ data:;",
            $response->getHeaderLine('Content-Security-Policy'),
        );
    }

    public function testTheShownTokenExchangesForThatParticipant(): void
    {
        $app = $this->getTestApp();
        $this->createLoginParticipant($app);
        $participant = $this->createLoginParticipant($app);
        $loginToken = $this->shownToken($this->createLogin($participant));

        $exchange = $this->createApiRequest('/v3/device/login/exchange', self::API_KEY, 'POST');
        $exchange->getBody()->write(json_encode(['loginToken' => $loginToken], JSON_THROW_ON_ERROR));
        $session = $this->decodeJson($app->handle($exchange));

        self::assertSame('approved', $session['status']);
        self::assertIsString($session['sessionToken']);
        $read = $this->decodeJson($app->handle(
            $this->createApiRequest('/v3/programme/participant/session', self::API_KEY)
                ->withHeader('X-Kissj-Device-Session', $session['sessionToken']),
        ));
        self::assertIsArray($read['participant']);
        self::assertSame($participant->id, $read['participant']['id']);
    }

    public function testAParticipantWhoMayNotPairCannotCreateALogin(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app);
        $user = $participant->getUserButNotNull();
        $user->status = UserStatus::Cancelled;
        $this->getService($app, UserRepository::class)->persist($user);

        $this->assertCreatingALoginIsNotFound($app, $participant);
    }

    public function testAnEventWithoutACurrentClientCannotCreateALogin(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createPaidIstOnEvent($app, $this->testEvent($app), 'No client');
        $this->assertCreatingALoginIsNotFound($app, $participant);

        $this->createApiClientForTest(
            $app->getContainer(),
            $this->testEvent($app),
            ApiClientType::Event,
            self::API_KEY,
            DateTimeUtils::getDateTime('-1 minute'),
        );
        $this->assertCreatingALoginIsNotFound($app, $participant);
    }

    public function testACrossSiteRequestIsRefused(): void
    {
        $this->expectLog(Level::Warning, 'Cross-site request refused');
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app);

        $response = $this->createLogin($participant, ['Sec-Fetch-Site' => 'cross-site']);

        $this->assertRedirectedToLanding($app, $this->testEvent($app), $response);
        self::assertContains($this->translate($app, 'flash.error.crossSiteRequest'), $this->flashed($app));
        self::assertSame(0, $this->countLoginTokens($app));
    }

    public function testTheLanguageLinkOfThePageLeadsToTheDashboardInThatLanguage(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, self::API_KEY);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Language');
        $_SESSION['user'] = ['id' => $participant->getUserButNotNull()->id];
        $request = $this->createRequest($this->urlFor($app, 'showAppLogin', $event));

        $response = $this->getTestApp(false)->handle(
            $request->withUri($request->getUri()->withQuery('locale=en'))->withQueryParams(['locale' => 'en']),
        );

        self::assertSame(302, $response->getStatusCode());
        $dashboardPath = $this->urlFor($app, 'dashboard', $event);
        self::assertSame($dashboardPath, $response->getHeaderLine('Location'));
        self::assertSame(0, $this->countLoginTokens($app));
        $cookie = explode(';', $response->getHeaderLine('Set-Cookie'))[0];
        self::assertSame('locale=en', $cookie);
        $dashboard = $this->getTestApp(false)->handle(
            $this->createRequest($dashboardPath)->withHeader('Cookie', $cookie),
        );
        self::assertStringContainsString('value="Log a phone in with a QR code"', (string)$dashboard->getBody());
    }

    public function testOpeningThePagesAddressIsGuardedLikeThePost(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createPaidIstOnEvent($app, $this->testEvent($app), 'No client');
        $path = $this->urlFor($app, 'showAppLogin', $this->testEvent($app));

        $this->assertRedirectedToLanding($app, $this->testEvent($app), $app->handle($this->createRequest($path)));

        $_SESSION['user'] = ['id' => $participant->getUserButNotNull()->id];
        $this->expectException(HttpNotFoundException::class);
        $this->getTestApp(false)->handle($this->createRequest($path));
    }

    public function testALoggedOutRequestCreatesNoLogin(): void
    {
        $app = $this->getTestApp();
        $this->createLoginParticipant($app);

        $response = $app->handle($this->createRequest(self::LOGIN_PATH, 'POST'));

        $this->assertRedirectedToLanding($app, $this->testEvent($app), $response);
        self::assertSame(0, $this->countLoginTokens($app));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function assertCreatingALoginIsNotFound(App $app, Participant $participant): void
    {
        try {
            $this->createLogin($participant);
            self::fail('A login was created');
        } catch (HttpNotFoundException $exception) {
            self::assertSame(404, $exception->getCode());
        }

        self::assertSame(0, $this->countLoginTokens($app));
    }

    /**
     * @param array<string, string> $headers
     */
    private function createLogin(Participant $participant, array $headers = []): ResponseInterface
    {
        $_SESSION['user'] = ['id' => $participant->getUserButNotNull()->id];
        $request = $this->createRequest(self::LOGIN_PATH, 'POST');
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $this->getTestApp(false)->handle($request);
    }

    private function shownToken(ResponseInterface $response): string
    {
        self::assertSame(1, preg_match(self::LINK_PATTERN, (string)$response->getBody(), $link));

        return $link[2];
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function countLoginTokens(App $app): int
    {
        return $this->getService($app, DeviceLoginTokenRepository::class)->countBy([]);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createLoginParticipant(App $app): Participant
    {
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);

        return $this->createPaidIstOnEvent($app, $event, 'Login');
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function testEvent(App $app): Event
    {
        return $this->getService($app, EventRepository::class)->getOneBy(['slug' => self::EVENT_SLUG]);
    }
}
