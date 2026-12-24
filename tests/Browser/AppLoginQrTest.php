<?php

declare(strict_types=1);

namespace Tests\Browser;

use Facebook\WebDriver\Remote\RemoteWebElement;
use Facebook\WebDriver\WebDriverBy;
use kissj\ApiClient\ApiClientType;
use kissj\Application\DateTimeUtils;
use kissj\Device\DeviceLoginToken;
use kissj\Device\DeviceLoginTokenRepository;
use kissj\Device\DeviceSessionRepository;
use kissj\Event\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Slim\App;

/**
 * @phpstan-type Card array{
 *     formShown: bool,
 *     buttonEnabled: bool,
 *     panelShown: bool,
 *     expiredShown: bool,
 *     drawings: int,
 *     drawing: string|null,
 * }
 */
class AppLoginQrTest extends BrowserTestCase
{
    private const string PHONE_USER_AGENT = 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36'
        . ' (KHTML, like Gecko) Chrome/143.0.0.0 Mobile Safari/537.36';
    private const string BUTTON = 'form.js-app-login-qr input[type="submit"]';
    private const string DISCONNECT_BUTTON = '#devicePairing form[action$="/appDisconnect"] input[type="submit"]';
    private const string DISCONNECT_QUESTION = 'Opravdu odpojit všechna zařízení?'
        . ' V aplikaci se pak musíš přihlásit znovu.';

    private const string READ_CARD = <<<'JS'
        const isShown = (selector) => document.querySelector(selector)?.checkVisibility() ?? false;
        const holder = document.querySelector('.js-app-login-qr-code');
        const drawing = holder?.querySelector(':scope > svg');

        return {
            formShown: isShown('form.js-app-login-qr'),
            buttonEnabled: document.querySelector('form.js-app-login-qr input')?.disabled === false,
            panelShown: isShown('.js-app-login-qr-panel'),
            expiredShown: isShown('.js-app-login-qr-expired'),
            drawings: holder?.childNodes.length ?? 0,
            drawing: drawing instanceof SVGSVGElement && drawing.getBoundingClientRect().width > 0
                ? drawing.outerHTML
                : null,
        };
        JS;

    /** @var App<ContainerInterface> */
    private App $app;
    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app = $this->getTestApp();
        $this->event = $this->authorizeEventForApi($this->app, 'test-event-slug', 'app-login-qr-key');
        $this->startServer();
    }

    public function testAClickDrawsTheQrCodeInTheCard(): void
    {
        $this->openDashboard();
        $before = $this->readCard();
        self::assertTrue($before['formShown']);
        self::assertFalse($before['panelShown']);
        self::assertFalse($before['expiredShown']);

        $this->button()->click();

        $this->assertQrCodeShown($this->waitForQrCode());
        self::assertSame($this->dashboardPath(), $this->currentPath());
        self::assertCount(1, $this->storedLoginTokens());
    }

    public function testAnExpiredQrCodeGivesWayToTheButtonAndANewOne(): void
    {
        $this->openDashboard();
        // only the first code is short-lived, the second one stays for the assertions
        $this->browser()->executeScript(<<<'JS'
            const realFetch = window.fetch;
            let calls = 0;
            window.fetch = async (...request) => {
                calls += 1;
                const response = await realFetch(...request);

                return calls === 1
                    ? Response.json({ ...await response.json(), validForSeconds: 2 })
                    : response;
            };
            JS);

        $this->button()->click();
        $first = $this->waitForQrCode();
        $firstTokens = $this->storedLoginTokens();

        $expired = $this->waitForCard(
            static fn (array $card): bool => $card['expiredShown'],
            'The QR code did not expire',
        );
        self::assertSame(0, $expired['drawings']);
        self::assertFalse($expired['panelShown']);
        self::assertTrue($expired['formShown']);
        self::assertTrue($expired['buttonEnabled']);

        $this->button()->click();
        $second = $this->waitForQrCode();

        $this->assertQrCodeShown($second);
        self::assertNotSame($first['drawing'], $second['drawing']);
        self::assertNotSame($firstTokens, $this->storedLoginTokens());
    }

    #[DataProvider('provideFailedRequests')]
    public function testAFailedRequestOpensThePageWithTheQrCode(string $answer): void
    {
        $this->openDashboard();
        $this->replaceFirstAnswer($answer);

        $this->button()->click();

        $this->assertPageWithTheQrCodeOpens();
        $this->assertAnswerWasReplaced();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideFailedRequests(): iterable
    {
        yield 'no connection' => ['throw new TypeError("Failed to fetch")'];
        yield 'an error with a body like a good answer' => [
            'const good = await realFetch(...request); return new Response(await good.text(), { status: 500 })',
        ];
        yield 'an answer that is not JSON' => ['return new Response("<!DOCTYPE html><p>Login</p>")'];
        yield 'a drawing that is not an SVG' => [
            'return Response.json({ qrSvg: "<p xmlns=\"http://www.w3.org/1999/xhtml\">QR</p>", validForSeconds: 300 })',
        ];
        yield 'a broken SVG' => [
            'return Response.json({ qrSvg: "<svg xmlns=\"http://www.w3.org/2000/svg\"><path>", validForSeconds: 300 })',
        ];
    }

    public function testADoubleClickSendsOneRequest(): void
    {
        $this->openDashboard();
        // the answer waits, so a fast server cannot hide the button before the second click
        $this->browser()->executeScript(<<<'JS'
            const realFetch = window.fetch;
            window.heldRequests = [];
            window.fetch = async (...request) => {
                await new Promise((resolve) => window.heldRequests.push(resolve));

                return realFetch(...request);
            };
            JS);
        $button = $this->button();
        $button->getLocationOnScreenOnceScrolledIntoView();

        $this->browser()->action()->doubleClick($button)->perform();

        self::assertSame(1, $this->browser()->executeScript('return window.heldRequests.length;'));
        $this->browser()->executeScript('window.heldRequests.forEach((release) => release());');
        $this->assertQrCodeShown($this->waitForQrCode());
    }

    public function testTheButtonWorksAfterTheWayBackFromThePageWithTheQrCode(): void
    {
        $this->openDashboard();
        $this->replaceFirstAnswer('throw new TypeError("Failed to fetch")');
        $this->browser()->executeScript('window.leftForTheQrPage = true;');
        $this->button()->click();
        $this->assertPageWithTheQrCodeOpens();
        $this->assertAnswerWasReplaced();
        $tokensOfThePage = $this->storedLoginTokens();

        $this->browser()->navigate()->back();
        $this->waitForPath($this->dashboardPath());
        self::assertTrue(
            $this->browser()->executeScript('return window.leftForTheQrPage === true;'),
            'Chrome loaded the dashboard again, a restored page is the one whose button could stay disabled',
        );
        $this->button()->click();

        $this->assertQrCodeShown($this->waitForQrCode());
        self::assertNotSame($tokensOfThePage, $this->storedLoginTokens());
    }

    public function testWithoutJavascriptTheButtonOpensThePageWithTheQrCode(): void
    {
        $this->openDashboard(javascript: false);

        $this->button()->click();

        $this->assertPageWithTheQrCodeOpens();
        self::assertCount(1, $this->storedLoginTokens());
    }

    public function testAPhoneGetsNeitherTheScriptNorTheQrCard(): void
    {
        $this->openDashboard(self::PHONE_USER_AGENT);

        $openApp = $this->browser()->findElement(WebDriverBy::cssSelector('#devicePairing form[action$="/appOpen"]'));
        self::assertTrue($openApp->isDisplayed());
        self::assertCount(0, $this->browser()->findElements(WebDriverBy::cssSelector('[class*="js-app-login-qr"]')));
        self::assertCount(0, $this->browser()->findElements(WebDriverBy::cssSelector('script[src*="app-login-qr"]')));
        self::assertCount(0, $this->browser()->findElements(WebDriverBy::cssSelector('form[action$="/appLogin"]')));
    }

    #[DataProvider('provideUserAgents')]
    public function testTheAppOpensInANewWindow(string $userAgent, bool $folded): void
    {
        $this->openDashboard($userAgent);
        $dashboard = $this->browser()->getWindowHandle();
        if ($folded) {
            $this->openFold();
        }

        $this->browser()
            ->findElement(WebDriverBy::cssSelector('#devicePairing form[action$="/appOpen"] input[type="submit"]'))
            ->click();

        $this->waitUntil(
            fn (): bool => count($this->browser()->getWindowHandles()) === 2,
            'No new window opened',
        );
        self::assertSame($this->dashboardPath(), $this->currentPath());
        /** @var list<string> $windows */
        $windows = $this->browser()->getWindowHandles();
        [$appWindow] = array_values(array_diff($windows, [$dashboard]));
        $this->browser()->switchTo()->window($appWindow);
        // the app itself is not served here, the address is enough
        $this->waitForPath('/test-event-slug/prihlaseni');
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideUserAgents(): iterable
    {
        yield 'phone' => [self::PHONE_USER_AGENT, false];
        yield 'computer' => [self::COMPUTER_USER_AGENT, true];
    }

    #[DataProvider('provideUserAgents')]
    public function testDismissingTheQuestionKeepsTheDevices(string $userAgent, bool $folded): void
    {
        $this->openDashboard($userAgent, connected: true);

        $this->browser()->findElement(WebDriverBy::cssSelector(self::DISCONNECT_BUTTON))->click();
        $question = $this->browser()->switchTo()->alert();
        self::assertSame(self::DISCONNECT_QUESTION, $question->getText());
        $question->dismiss();

        self::assertSame($this->dashboardPath(), $this->currentPath());
        self::assertSame(1, $this->getService($this->app, DeviceSessionRepository::class)->countBy([]));
    }

    #[DataProvider('provideUserAgents')]
    public function testAcceptingTheQuestionDisconnects(string $userAgent, bool $folded): void
    {
        $this->openDashboard($userAgent, connected: true);

        $this->browser()->findElement(WebDriverBy::cssSelector(self::DISCONNECT_BUTTON))->click();
        $this->browser()->switchTo()->alert()->accept();

        $this->waitUntil(
            fn (): bool => $this->browser()->executeScript(
                "return document.body.innerText.includes('Všechna zařízení jsou odpojena.');",
            ) === true,
            'The devices were not disconnected',
        );
        self::assertSame($this->dashboardPath(), $this->currentPath());
        self::assertCount(0, $this->browser()->findElements(WebDriverBy::cssSelector(self::DISCONNECT_BUTTON)));
        self::assertSame(0, $this->getService($this->app, DeviceSessionRepository::class)->countBy([]));
    }

    public function testTheConnectedCardDrawsTheQrCode(): void
    {
        $this->openDashboard(connected: true);

        $this->button()->click();

        $this->assertQrCodeShown($this->waitForQrCode());
        self::assertStringContainsString(
            'Propojený telefon rovnou otevře aplikaci, jiný se propojí.',
            $this->browser()->findElement(WebDriverBy::cssSelector('.js-app-login-qr-panel'))->getText(),
        );
    }

    public function testTheTrainingCardKeepsItsHeightWhenTheLoginCardGrows(): void
    {
        $this->event = $this->getNavigamusTestEvent($this->app);
        $this->mutateEventForTest(
            $this->app->getContainer(),
            $this->event,
            ['endDay' => DateTimeUtils::getDateTime('+10 days')],
        );
        $this->createApiClientForTest(
            $this->app->getContainer(),
            $this->event,
            ApiClientType::Event,
            'app-login-height-key',
        );
        $this->openDashboard();
        $before = $this->readCardBoxes();
        self::assertSame($before['trainingTop'], $before['loginTop'], 'the cards are side by side');

        $this->openFold();
        $unfolded = $this->readCardBoxes();
        $this->button()->click();
        $this->waitForQrCode();
        $withQrCode = $this->readCardBoxes();

        self::assertGreaterThan($before['loginHeight'], $unfolded['loginHeight']);
        self::assertGreaterThan($unfolded['loginHeight'], $withQrCode['loginHeight']);
        self::assertSame($before['trainingHeight'], $unfolded['trainingHeight']);
        self::assertSame($before['trainingHeight'], $withQrCode['trainingHeight']);
        self::assertLessThan($before['loginHeight'], $before['trainingHeight']);
    }

    private function openFold(): void
    {
        $this->browser()->findElement(WebDriverBy::cssSelector('#devicePairing .card-fold > summary'))->click();
    }

    /**
     * @return array{trainingTop: int, trainingHeight: int, loginTop: int, loginHeight: int}
     */
    private function readCardBoxes(): array
    {
        /** @var array{trainingTop: int, trainingHeight: int, loginTop: int, loginHeight: int} $boxes */
        $boxes = $this->browser()->executeScript(<<<'JS'
            const training = document.querySelector('#dashboardDeals').getBoundingClientRect();
            const login = document.querySelector('#devicePairing').getBoundingClientRect();

            return {
                trainingTop: Math.round(training.top),
                trainingHeight: Math.round(training.height),
                loginTop: Math.round(login.top),
                loginHeight: Math.round(login.height),
            };
            JS);

        return $boxes;
    }

    private function openDashboard(
        string $userAgent = self::COMPUTER_USER_AGENT,
        bool $javascript = true,
        bool $connected = false,
    ): void {
        $participant = $this->createPaidIstOnEvent($this->app, $this->event, 'Login');
        if ($connected) {
            $this->createDeviceSession($this->app, $participant);
        }
        $this->startBrowser($userAgent, $javascript);
        $this->logIn($this->app, $participant);
        $this->waitForPath($this->dashboardPath());
    }

    private function replaceFirstAnswer(string $answer): void
    {
        $this->browser()->executeScript(<<<JS
            const realFetch = window.fetch;
            window.fetch = async (...request) => {
                window.fetch = realFetch;
                sessionStorage.setItem('answerReplaced', 'yes');
                {$answer};
            };
            JS);
    }

    /** Without the script the form opens the page too, so the page alone does not show that the script did it */
    private function assertAnswerWasReplaced(): void
    {
        self::assertSame('yes', $this->browser()->executeScript("return sessionStorage.getItem('answerReplaced');"));
    }

    private function button(): RemoteWebElement
    {
        return $this->browser()->findElement(WebDriverBy::cssSelector(self::BUTTON));
    }

    /**
     * @return Card
     */
    private function waitForQrCode(): array
    {
        return $this->waitForCard(static fn (array $card): bool => $card['drawing'] !== null, 'No QR code in the card');
    }

    /**
     * @param callable(Card): bool $condition
     * @return Card
     */
    private function waitForCard(callable $condition, string $message): array
    {
        return $this->waitUntil(function () use ($condition): ?array {
            $card = $this->readCard();

            return $condition($card) ? $card : null;
        }, $message);
    }

    /**
     * @param Card $card
     */
    private function assertQrCodeShown(array $card): void
    {
        self::assertNotNull($card['drawing']);
        self::assertSame(1, $card['drawings']);
        self::assertTrue($card['panelShown']);
        self::assertFalse($card['formShown']);
        self::assertFalse($card['expiredShown']);
    }

    private function assertPageWithTheQrCodeOpens(): void
    {
        $this->waitForPath($this->urlFor($this->app, 'createAppLogin', $this->event));
        $image = $this->browser()->findElement(WebDriverBy::cssSelector('.card img[src^="data:image/png;base64,"]'));
        self::assertGreaterThan(0, $image->getSize()->getWidth());
    }

    /**
     * @return Card
     */
    private function readCard(): array
    {
        /** @var Card $card */
        $card = $this->browser()->executeScript(self::READ_CARD);

        return $card;
    }

    private function dashboardPath(): string
    {
        return $this->urlFor($this->app, 'dashboard', $this->event);
    }

    /**
     * @return list<string> hashes; a new token of a participant takes the place of the old one
     */
    private function storedLoginTokens(): array
    {
        return array_values(array_map(
            static fn (DeviceLoginToken $loginToken): string => $loginToken->tokenHash,
            $this->getService($this->app, DeviceLoginTokenRepository::class)->findBy([]),
        ));
    }
}
