<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\ApiClient\ApiClientType;
use kissj\Application\DateTimeUtils;
use kissj\Device\DeviceLoginTokenRepository;
use kissj\Device\DevicePairingRepository;
use kissj\Device\DevicePairingStatus;
use kissj\Device\DeviceSessionRepository;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Participant\Participant;
use kissj\User\UserRepository;
use kissj\User\UserStatus;
use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Exception\HttpNotFoundException;
use Tests\AppTestCase;
use Tests\Unit\Device\DevicePairingCodesTest;

class DeviceLoginWebTest extends AppTestCase
{
    private const string EVENT_SLUG = 'test-event-slug';
    private const string API_KEY = 'device-login-web-key';
    private const string LOGIN_PATH = '/v2/event/test-event-slug/participant/appLogin';
    private const string OPEN_PATH = '/v2/event/test-event-slug/participant/appOpen';
    private const string PAIRING_PATH = '/v2/event/test-event-slug/participant/pairing';
    private const string DISCONNECT_PATH = '/v2/event/test-event-slug/participant/appDisconnect';
    private const array PHONE_HEADERS = [
        'User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) AppleWebKit/605.1.15'
            . ' (KHTML, like Gecko) Version/18.5 Mobile/15E148 Safari/604.1',
    ];
    private const string ADDRESS_PATTERN
        = 'https://app\.example/test-event-slug/prihlaseni\?kod=(?<token>[0-9a-f]{64})&ucastnik=(?<participant>\d+)';
    private const string LINK_PATTERN = '#<a [^>]*href="(?<address>[^"]*/prihlaseni[^"]*)"[^>]*>(?<label>[^<]*)</a>#';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setEnv('EVENT_APP_URL', 'https://app.example');
    }

    public function testTheComputerCardLeadsWithTheQrButton(): void
    {
        $card = $this->renderCard($this->createLoginParticipant($this->getTestApp()));

        self::assertStringContainsString('Programy a přihlašování na ně najdeš v aplikaci akce.', $card);
        $qrForm = $this->formTo($card, self::LOGIN_PATH);
        self::assertStringContainsString('class="js-app-login-qr"', $qrForm);
        self::assertStringContainsString('value="Ukázat programy v aplikaci v telefonu"', $qrForm);
        self::assertMatchesRegularExpression('#<div class="js-app-login-qr-panel"[^>]* hidden>#', $card);
        self::assertMatchesRegularExpression('#<p class="[^"]*js-app-login-qr-expired" role="status" hidden>#', $card);
        self::assertStringContainsString('Naskenuj kód foťákem telefonu.', $card);
        self::assertStringContainsString('Kód platí 5 minut a jde použít jen jednou.', $card);
        self::assertStringContainsString('Kód vypršel, vytvoř si nový.', $card);
        self::assertMatchesRegularExpression(
            '#js-app-login-qr-code"\s+role="img"\s+aria-label="QR kód pro přihlášení telefonu"\s*></div>#',
            $card,
        );
        self::assertStringContainsString('<summary>Jiné možnosti</summary>', $card);
        self::assertStringContainsString(
            'value="Otevřít aplikaci na tomhle zařízení"',
            $this->formTo($card, self::OPEN_PATH),
        );
        $this->assertOpensInANewWindow($this->formTo($card, self::OPEN_PATH));
        self::assertStringContainsString(
            'Máš kód z aplikace? Zadej ho sem:',
            $this->formTo($card, self::PAIRING_PATH),
        );
        self::assertMatchesRegularExpression('#<script src="[^"]*/js/app-login-qr\.js" defer></script>#', $card);
        self::assertStringNotContainsString('Otevřít programy v aplikaci"', $card);
        self::assertStringNotContainsString('Mám kód z aplikace', $card);
    }

    public function testTheComputerButtonPostsToTheQrPage(): void
    {
        $participant = $this->createLoginParticipant($this->getTestApp());

        $qrForm = $this->formTo($this->renderCard($participant), self::LOGIN_PATH);
        self::assertMatchesRegularExpression('#^<form\s+method="POST"#', $qrForm);

        $page = $this->createLogin($participant);
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('<h2>Přihlášení do aplikace akce</h2>', (string)$page->getBody());
    }

    public function testThePhoneCardLeadsWithTheAppButton(): void
    {
        $card = $this->renderCard($this->createLoginParticipant($this->getTestApp()), self::PHONE_HEADERS);

        self::assertStringContainsString('Programy a přihlašování na ně najdeš v aplikaci akce.', $card);
        self::assertStringContainsString(
            'value="Otevřít programy v aplikaci"',
            $this->formTo($card, self::OPEN_PATH),
        );
        $this->assertOpensInANewWindow($this->formTo($card, self::OPEN_PATH));
        self::assertStringContainsString('<summary>Mám kód z aplikace</summary>', $card);
        self::assertStringContainsString(
            'Zadej kód, který ti aplikace ukázala:',
            $this->formTo($card, self::PAIRING_PATH),
        );
        self::assertStringNotContainsString(self::LOGIN_PATH, $card);
        self::assertStringNotContainsString('js-app-login-qr', $card);
        self::assertStringNotContainsString('<script', $card);
        self::assertStringNotContainsString('Jiné možnosti', $card);
        self::assertStringNotContainsString('Otevřít aplikaci na tomhle zařízení', $card);
    }

    public function testTheConnectedComputerCardLeadsWithTheCodeButton(): void
    {
        $card = $this->renderConnectedCard();

        $lead = 'Aplikaci akce máš propojenou, otevři si ji v telefonu.';
        self::assertSame(1, substr_count($card, $lead));
        self::assertSame(1, substr_count($card, 'Propojeno zařízení: 1'));
        self::assertStringNotContainsString('Programy a přihlašování na ně najdeš v aplikaci akce.', $card);
        $qrForm = $this->formTo($card, self::LOGIN_PATH);
        self::assertStringContainsString('class="js-app-login-qr"', $qrForm);
        self::assertStringContainsString('value="Ukázat kód pro otevření v telefonu"', $qrForm);
        self::assertStringNotContainsString('Ukázat programy v aplikaci v telefonu', $card);
        self::assertStringContainsString(
            'Naskenuj kód foťákem telefonu. Propojený telefon rovnou otevře aplikaci, jiný se propojí.',
            $card,
        );
        self::assertStringContainsString('<summary>Jiné možnosti</summary>', $card);
        self::assertStringContainsString(
            'value="Otevřít aplikaci na tomhle zařízení"',
            $this->formTo($card, self::OPEN_PATH),
        );
        self::assertSame(1, substr_count($card, '<details'));
        self::assertDoesNotMatchRegularExpression('#<details[^>]* open#', $card);
        $this->assertInThisOrder($card, [
            $lead,
            'Propojeno zařízení: 1',
            $this->formTo($card, self::LOGIN_PATH),
            '<details',
            $this->formTo($card, self::DISCONNECT_PATH),
        ]);
        self::assertStringNotContainsString('<a ', $card);
        self::assertStringNotContainsString('app.example', $card);
    }

    public function testTheConnectedPhoneCardLeadsWithTheAppButton(): void
    {
        $card = $this->renderConnectedCard(self::PHONE_HEADERS);

        self::assertStringContainsString('Aplikaci akce máš propojenou.', $card);
        self::assertStringContainsString('Propojeno zařízení: 1', $card);
        self::assertStringNotContainsString('otevři si ji v telefonu', $card);
        self::assertStringNotContainsString('Programy a přihlašování na ně najdeš v aplikaci akce.', $card);
        self::assertStringContainsString(
            'value="Otevřít programy v aplikaci"',
            $this->formTo($card, self::OPEN_PATH),
        );
        $this->assertOpensInANewWindow($this->formTo($card, self::OPEN_PATH));
        self::assertStringContainsString('<summary>Mám kód z aplikace</summary>', $card);
        self::assertStringNotContainsString(self::LOGIN_PATH, $card);
        self::assertStringNotContainsString('js-app-login-qr', $card);
        $this->assertInThisOrder($card, [
            'Aplikaci akce máš propojenou.',
            $this->formTo($card, self::OPEN_PATH),
            '<details',
            $this->formTo($card, self::DISCONNECT_PATH),
        ]);
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('provideLayouts')]
    public function testTheConnectedCardWithoutAnAppAddress(array $headers): void
    {
        $this->setEnv('EVENT_APP_URL', '');

        $card = $this->renderConnectedCard($headers);

        self::assertStringContainsString('Aplikaci akce máš propojenou.', $card);
        self::assertStringContainsString('Propojeno zařízení: 1', $card);
        self::assertStringContainsString(
            'Programy a přihlašování na ně najdeš v aplikaci akce. Otevři ji a zadej sem kód, který ti ukáže:',
            $this->formTo($card, self::PAIRING_PATH),
        );
        self::assertSame(2, substr_count($card, '<form'));
        self::assertStringNotContainsString('<details', $card);
        self::assertStringNotContainsString(self::LOGIN_PATH, $card);
        self::assertStringNotContainsString(self::OPEN_PATH, $card);
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('provideLayouts')]
    public function testTheDisconnectAsksFirst(array $headers): void
    {
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app);
        $cardBefore = $this->renderCard($participant, $headers);
        $this->createDeviceSession($app, $participant);

        $card = $this->renderCard($participant, $headers);

        $form = $this->formTo($card, self::DISCONNECT_PATH);
        self::assertMatchesRegularExpression('#^<form\s+method="POST"#', $form);
        self::assertStringContainsString(
            'data-confirm="Opravdu odpojit všechna zařízení? V aplikaci se pak musíš přihlásit znovu."',
            $form,
        );
        self::assertStringContainsString('value="Odpojit všechna zařízení"', $form);
        self::assertStringContainsString('class="btn-link"', $form);
        self::assertStringNotContainsString('target=', $form);
        self::assertMatchesRegularExpression('#<script src="[^"]*/js/confirm-submit\.js" defer></script>#', $card);
        self::assertStringNotContainsString(self::DISCONNECT_PATH, $cardBefore);
        self::assertStringNotContainsString('confirm-submit.js', $cardBefore);
        self::assertStringNotContainsString('Propojeno zařízení', $cardBefore);
    }

    public function testDisconnectingCutsTheDevicesAndReturnsToTheDashboard(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app);
        $this->createDeviceSession($app, $participant);

        $response = $this->postAs($participant, self::DISCONNECT_PATH);

        self::assertSame(302, $response->getStatusCode());
        self::assertStringEndsWith(
            '/v2/event/test-event-slug/participant/dashboard',
            $response->getHeaderLine('Location'),
        );
        self::assertContains('Všechna zařízení jsou odpojena.', $this->flashed($app));
        self::assertSame(0, $this->getService($app, DeviceSessionRepository::class)->countBy([]));
        $card = $this->renderCard($participant);
        self::assertStringContainsString('Programy a přihlašování na ně najdeš v aplikaci akce.', $card);
        self::assertStringNotContainsString('Propojeno zařízení', $card);
    }

    public function testDisconnectingIsGuardedLikeTheQr(): void
    {
        $this->expectLog(Level::Warning, 'Cross-site request refused');
        $app = $this->getTestApp();
        $participant = $this->createPaidIstOnEvent($app, $this->testEvent($app), 'Guarded');
        $this->createDeviceSession($app, $participant);
        $this->assertDisconnectingIsNotFound($app, $participant);

        $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $crossSite = $this->postAs($participant, self::DISCONNECT_PATH, ['Sec-Fetch-Site' => 'cross-site']);
        $this->assertRedirectedToLanding($app, $this->testEvent($app), $crossSite);
        self::assertContains($this->translate($app, 'flash.error.crossSiteRequest'), $this->flashed($app));
        self::assertSame(1, $this->getService($app, DeviceSessionRepository::class)->countBy([]));

        $_SESSION = [];
        $loggedOut = $this->getTestApp(false)->handle($this->createRequest(self::DISCONNECT_PATH, 'POST'));
        $this->assertRedirectedToLanding($app, $this->testEvent($app), $loggedOut);
        self::assertSame(1, $this->getService($app, DeviceSessionRepository::class)->countBy([]));

        $this->cancel($app, $participant);
        $this->assertDisconnectingIsNotFound($app, $participant);
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('provideLayouts')]
    public function testTheSentenceHasNoLinkToTheApp(array $headers): void
    {
        $card = $this->renderCard($this->createLoginParticipant($this->getTestApp()), $headers);

        self::assertStringNotContainsString('<a ', $card);
        self::assertStringNotContainsString('app.example', $card);
        self::assertSame(1, substr_count($card, 'target='), 'only the button to the app opens a new window');
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('provideLayouts')]
    public function testWithoutAnAppAddressTheCardIsTheNumberForm(array $headers): void
    {
        $this->setEnv('EVENT_APP_URL', '');

        $card = $this->renderCard($this->createLoginParticipant($this->getTestApp()), $headers);

        self::assertStringContainsString(
            'Programy a přihlašování na ně najdeš v aplikaci akce. Otevři ji a zadej sem kód, který ti ukáže:',
            $this->formTo($card, self::PAIRING_PATH),
        );
        self::assertSame(1, substr_count($card, '<form'));
        self::assertStringNotContainsString('<details', $card);
        self::assertStringNotContainsString('<script', $card);
        self::assertStringNotContainsString(self::LOGIN_PATH, $card);
        self::assertStringNotContainsString(self::OPEN_PATH, $card);
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('provideLayouts')]
    public function testTheFoldsAreClosed(array $headers): void
    {
        $card = $this->renderCard($this->createLoginParticipant($this->getTestApp()), $headers);

        self::assertSame(1, substr_count($card, '<details'));
        self::assertDoesNotMatchRegularExpression('#<details[^>]* open#', $card);
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('provideLayouts')]
    public function testACodeInTheAddressOpensTheFoldAndAsksOnce(array $headers): void
    {
        $participant = $this->createLoginParticipant($this->getTestApp());

        $card = $this->renderCard($participant, $headers, ['code' => '483291']);

        self::assertMatchesRegularExpression('#<details[^>]* open>#', $card);
        self::assertSame(1, substr_count($card, 'Aplikace ti ukázala kód 483 291?'));
        [$confirmForm, $numberForm] = $this->pairingForms($card);
        self::assertGreaterThan(strpos($card, '<details'), strpos($card, $confirmForm));
        $this->assertAsksForTheCode($confirmForm);
        $this->assertIsTheNumberForm($numberForm);
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('provideLayouts')]
    public function testACodeInTheAddressAsksOnceOnTheConnectedCard(array $headers): void
    {
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app);
        $this->createDeviceSession($app, $participant);

        $card = $this->renderCard($participant, $headers, ['code' => '483291']);

        self::assertMatchesRegularExpression('#<details[^>]* open>#', $card);
        self::assertSame(1, substr_count($card, 'Aplikace ti ukázala kód 483 291?'));
        [$confirmForm, $numberForm] = $this->pairingForms($card);
        $this->assertAsksForTheCode($confirmForm);
        $this->assertIsTheNumberForm($numberForm);
        $this->assertInThisOrder($card, [
            '<details',
            $confirmForm,
            $numberForm,
            '</details>',
            $this->formTo($card, self::DISCONNECT_PATH),
        ]);
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('provideLayouts')]
    public function testTheEnrolmentLineComesBeforeTheDisconnect(array $headers): void
    {
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app);
        $this->createDeviceSession($app, $participant);
        $this->openProgrammeEnrolmentWindow($app);

        $card = $this->renderCard($participant, $headers);

        self::assertSame(1, substr_count($card, 'Propojeno zařízení: 1'));
        $this->assertInThisOrder($card, [
            'Přihlašování na programy je teď otevřené.',
            $this->formTo($card, self::DISCONNECT_PATH),
        ]);
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('provideLayouts')]
    public function testWithoutAnAppAddressTheQuestionShowsAboveTheForm(array $headers): void
    {
        $this->setEnv('EVENT_APP_URL', '');
        $participant = $this->createLoginParticipant($this->getTestApp());

        $card = $this->renderCard($participant, $headers, ['code' => '483291']);

        self::assertStringNotContainsString('<details', $card);
        [$confirmForm, $numberForm] = $this->pairingForms($card);
        $this->assertAsksForTheCode($confirmForm);
        $this->assertIsTheNumberForm($numberForm);
    }

    public function testConfirmingTheShownCodePairsTheDevice(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app);
        $pairing = $this->createDevicePairing($app, $this->testEvent($app), '483291');
        [$confirmForm] = $this->pairingForms($this->renderCard($participant, [], ['code' => '483291']));
        self::assertSame(1, preg_match('#name="code" value="([^"]*)"#', $confirmForm, $field));

        $response = $this->postAs($participant, self::PAIRING_PATH, body: ['code' => $field[1]]);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame(
            $this->urlFor($app, 'dashboard', $this->testEvent($app)),
            $response->getHeaderLine('Location'),
        );
        $stored = $this->getService($app, DevicePairingRepository::class)->get($pairing->id);
        self::assertSame(DevicePairingStatus::Approved, $stored->status);
        self::assertSame($participant->id, $stored->participant?->id);
    }

    public function testShowingTheQuestionPairsNothing(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app);
        $pairing = $this->createDevicePairing($app, $this->testEvent($app), '483291');

        $this->renderCard($participant, [], ['code' => '483291']);

        $stored = $this->getService($app, DevicePairingRepository::class)->get($pairing->id);
        self::assertSame(DevicePairingStatus::Pending, $stored->status);
    }

    /** The whole page is the one without a code, so the sent value is not echoed anywhere in it */
    #[DataProviderExternal(DevicePairingCodesTest::class, 'provideMalformedCodes')]
    public function testAMalformedCodeInTheAddressIsIgnored(mixed $code): void
    {
        $participant = $this->createLoginParticipant($this->getTestApp());

        $page = $this->renderDashboardBody($participant, [], ['code' => $code]);

        self::assertDoesNotMatchRegularExpression('#<details[^>]* open#', $this->cardBody($page, 'devicePairing'));
        self::assertStringNotContainsString('Ano, propojit', $page);
        self::assertSame($this->renderDashboardBody($participant), $page);
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function provideLayouts(): iterable
    {
        yield 'computer' => [[]];
        yield 'phone' => [self::PHONE_HEADERS];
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
        self::assertSame('Otevřít v appce', trim($link['label']));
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

    public function testTheQrPageLinksTheAddressWithTheParticipant(): void
    {
        $app = $this->getTestApp();
        $this->createLoginParticipant($app);
        $participant = $this->createLoginParticipant($app);

        $address = $this->matchAddress($this->shownAddress($this->createLogin($participant)));

        self::assertSame((string)$participant->id, $address['participant']);
    }

    public function testAskedForJsonTheQrComesAsADrawing(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app);
        $this->createLogin($this->createLoginParticipant($app));
        $tokensBefore = $this->countLoginTokens($app);

        $response = $this->createLogin($participant, ['Accept' => 'application/json']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $answer = $this->decodeJson($response);
        self::assertSame(['qrSvg', 'validForSeconds'], array_keys($answer));
        self::assertIsString($answer['qrSvg']);
        self::assertStringStartsWith('<svg', $answer['qrSvg']);
        self::assertStringContainsString('viewBox="0 0 240 240"', $answer['qrSvg']);
        self::assertSame(300, $answer['validForSeconds']);
        self::assertSame($tokensBefore + 1, $this->countLoginTokens($app));
    }

    public function testTheJsonAnswerHoldsNoTokenText(): void
    {
        $app = $this->getTestApp();

        $response = $this->createLogin($this->createLoginParticipant($app), ['Accept' => 'application/json']);

        $body = (string)$response->getBody();
        self::assertStringContainsString('qrSvg', $body);
        self::assertDoesNotMatchRegularExpression('/[0-9a-f]{64}/', $body);
        self::assertStringNotContainsString('prihlaseni', $body);
    }

    public function testOpeningTheAppRedirectsToTheLoginAddress(): void
    {
        $app = $this->getTestApp();
        $this->createLoginParticipant($app);
        $participant = $this->createLoginParticipant($app);

        $response = $this->openApp($participant);

        self::assertSame(303, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame('', (string)$response->getBody());
        $address = $this->matchAddress($response->getHeaderLine('Location'));
        self::assertSame((string)$participant->id, $address['participant']);
        $this->assertExchangesFor($app, $participant, $address['token']);
    }

    public function testOpeningTheAppWritesNoTokenToTheLog(): void
    {
        $app = $this->getTestApp();

        $response = $this->openApp($this->createLoginParticipant($app));

        $loginToken = $this->matchAddress($response->getHeaderLine('Location'))['token'];
        self::assertCount(1, $this->getLoggedContexts('Device login token created'));
        $this->assertNotLogged($loginToken);
        self::assertStringNotContainsString($loginToken, json_encode($_SESSION, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString(
            $loginToken,
            json_encode($response->withoutHeader('Location')->getHeaders(), JSON_THROW_ON_ERROR),
        );
    }

    public function testOpeningTheAppIsGuardedLikeTheQr(): void
    {
        $this->expectLog(Level::Warning, 'Cross-site request refused');
        $app = $this->getTestApp();
        $withoutClient = $this->createPaidIstOnEvent($app, $this->testEvent($app), 'No client');
        $this->assertPostingIsNotFound($app, $withoutClient, self::OPEN_PATH);

        $participant = $this->createLoginParticipant($app);
        $crossSite = $this->openApp($participant, ['Sec-Fetch-Site' => 'cross-site']);
        $this->assertRedirectedToLanding($app, $this->testEvent($app), $crossSite);
        self::assertContains($this->translate($app, 'flash.error.crossSiteRequest'), $this->flashed($app));
        self::assertSame(0, $this->countLoginTokens($app));

        $_SESSION = [];
        $loggedOut = $this->getTestApp(false)->handle($this->createRequest(self::OPEN_PATH, 'POST'));
        $this->assertRedirectedToLanding($app, $this->testEvent($app), $loggedOut);
        self::assertSame(0, $this->countLoginTokens($app));

        $this->setEnv('EVENT_APP_URL', '');
        $this->assertPostingIsNotFound($app, $participant, self::OPEN_PATH);

        $this->setEnv('EVENT_APP_URL', 'https://app.example');
        $this->cancel($app, $participant);
        $this->assertPostingIsNotFound($app, $participant, self::OPEN_PATH);
    }

    public function testTheTokenIsNowhereButInTheAddressAndTheQr(): void
    {
        $app = $this->getTestApp();

        $response = $this->createLogin($this->createLoginParticipant($app));

        $loginToken = $this->shownToken($response);
        self::assertSame(1, substr_count((string)$response->getBody(), $loginToken));
        self::assertStringNotContainsString($loginToken, json_encode($response->getHeaders(), JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($loginToken, json_encode($_SESSION, JSON_THROW_ON_ERROR));
        $this->assertNotLogged($loginToken);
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

        $this->assertExchangesFor($app, $participant, $loginToken);
    }

    public function testAParticipantWhoMayNotPairCannotCreateALogin(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app);
        $this->cancel($app, $participant);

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
        self::assertStringContainsString(
            'value="Show programmes in the app on your phone"',
            (string)$dashboard->getBody(),
        );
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
    private function assertExchangesFor(App $app, Participant $participant, string $loginToken): void
    {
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

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $query
     */
    private function renderCard(Participant $participant, array $headers = [], array $query = []): string
    {
        return $this->cardBody($this->renderDashboardBody($participant, $headers, $query), 'devicePairing');
    }

    /**
     * @return array{string, string} the confirming form and the number form, in the order of the card
     */
    private function pairingForms(string $card): array
    {
        preg_match_all('#<form[^>]* action="' . self::PAIRING_PATH . '".*?</form>#s', $card, $forms);
        self::assertCount(2, $forms[0]);

        return [$forms[0][0], $forms[0][1]];
    }

    private function assertAsksForTheCode(string $form): void
    {
        self::assertMatchesRegularExpression('#^<form\s+method="POST"#', $form);
        self::assertStringContainsString('Aplikace ti ukázala kód 483 291?', $form);
        self::assertStringContainsString('<input type="hidden" name="code" value="483291">', $form);
        self::assertStringContainsString('value="Ano, propojit"', $form);
    }

    private function assertIsTheNumberForm(string $form): void
    {
        self::assertStringContainsString('placeholder="123 456"', $form);
        self::assertStringContainsString('value="Propojit"', $form);
        self::assertStringNotContainsString('483291', $form);
    }

    private function assertOpensInANewWindow(string $form): void
    {
        self::assertMatchesRegularExpression('#^<form[^>]* target="_blank"[^>]* rel="noopener"[^>]*>#', $form);
    }

    private function formTo(string $card, string $path): string
    {
        self::assertSame(
            1,
            preg_match_all('#<form[^>]* action="' . preg_quote($path, '#') . '".*?</form>#s', $card, $forms),
            'the card has not one form to ' . $path,
        );

        return $forms[0][0];
    }

    /**
     * @param list<string> $parts
     */
    private function assertInThisOrder(string $card, array $parts): void
    {
        $positions = array_map(static fn (string $part): int|false => strpos($card, $part), $parts);
        self::assertNotContains(false, $positions);
        $sorted = $positions;
        sort($sorted);
        self::assertSame($sorted, $positions);
    }

    /**
     * @param array<string, string> $headers
     */
    private function renderConnectedCard(array $headers = []): string
    {
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app);
        $this->createDeviceSession($app, $participant);

        return $this->renderCard($participant, $headers);
    }

    private function assertNotLogged(string $loginToken): void
    {
        foreach ($this->getTestLogHandler()->getRecords() as $record) {
            self::assertStringNotContainsString($loginToken, json_encode($record->toArray(), JSON_THROW_ON_ERROR));
        }
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function assertCreatingALoginIsNotFound(App $app, Participant $participant): void
    {
        $this->assertPostingIsNotFound($app, $participant, self::LOGIN_PATH);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function assertPostingIsNotFound(App $app, Participant $participant, string $path): void
    {
        try {
            $this->postAs($participant, $path);
            self::fail('A login was created');
        } catch (HttpNotFoundException $exception) {
            self::assertSame(404, $exception->getCode());
        }

        self::assertSame(0, $this->countLoginTokens($app));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function assertDisconnectingIsNotFound(App $app, Participant $participant): void
    {
        try {
            $this->postAs($participant, self::DISCONNECT_PATH);
            self::fail('The devices were disconnected');
        } catch (HttpNotFoundException $exception) {
            self::assertSame(404, $exception->getCode());
        }

        self::assertSame(1, $this->getService($app, DeviceSessionRepository::class)->countBy([]));
    }

    /**
     * @param array<string, string> $headers
     */
    private function createLogin(Participant $participant, array $headers = []): ResponseInterface
    {
        return $this->postAs($participant, self::LOGIN_PATH, $headers);
    }

    /**
     * @param array<string, string> $headers
     */
    private function openApp(Participant $participant, array $headers = []): ResponseInterface
    {
        return $this->postAs($participant, self::OPEN_PATH, $headers);
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, string> $body
     */
    private function postAs(
        Participant $participant,
        string $path,
        array $headers = [],
        array $body = [],
    ): ResponseInterface {
        $_SESSION['user'] = ['id' => $participant->getUserButNotNull()->id];
        $request = $this->createRequest($path, 'POST', $body);
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $this->getTestApp(false)->handle($request);
    }

    private function shownToken(ResponseInterface $response): string
    {
        return $this->matchAddress($this->shownAddress($response))['token'];
    }

    private function shownAddress(ResponseInterface $response): string
    {
        self::assertSame(1, preg_match(self::LINK_PATTERN, (string)$response->getBody(), $link));

        return html_entity_decode($link['address']);
    }

    /**
     * @return array{token: string, participant: string}
     */
    private function matchAddress(string $address): array
    {
        self::assertSame(1, preg_match('#^' . self::ADDRESS_PATTERN . '$#D', $address, $match), 'not a login address');

        return ['token' => $match['token'], 'participant' => $match['participant']];
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function cancel(App $app, Participant $participant): void
    {
        $user = $participant->getUserButNotNull();
        $user->status = UserStatus::Cancelled;
        $this->getService($app, UserRepository::class)->persist($user);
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
