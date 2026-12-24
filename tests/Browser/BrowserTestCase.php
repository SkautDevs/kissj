<?php

declare(strict_types=1);

namespace Tests\Browser;

use Facebook\WebDriver\Chrome\ChromeOptions;
use Facebook\WebDriver\Remote\DesiredCapabilities;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use kissj\Participant\Participant;
use kissj\User\LoginToken;
use kissj\User\LoginTokenRepository;
use LogicException;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Slim\App;
use Tests\AppTestCase;
use Throwable;

/** Serves the application on the database of the test process and drives a Chrome in another container */
abstract class BrowserTestCase extends AppTestCase
{
    protected const string COMPUTER_USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36'
        . ' (KHTML, like Gecko) Chrome/143.0.0.0 Safari/537.36';

    private const string CHROME_URL_VARIABLE = 'TEST_CHROME_URL';
    private const string EVENT_APP_URL = 'https://app.example';
    private const int SESSION_TIMEOUT_MS = 60_000;
    private const int WAIT_TIMEOUT_SECONDS = 15;
    private const int WAIT_INTERVAL_MS = 50;

    private string $chromeUrl = '';
    private ?AppServer $server = null;
    private ?RemoteWebDriver $browser = null;
    private string $serverLog = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->chromeUrl = (string)getenv(self::CHROME_URL_VARIABLE);
        if ($this->chromeUrl === '') {
            self::fail(
                self::CHROME_URL_VARIABLE . ' is not set. Browser tests need a running Chrome, for example the image'
                    . ' selenium/standalone-chrome and ' . self::CHROME_URL_VARIABLE . '=http://chrome:4444',
            );
        }

        $this->setEnv('EVENT_APP_URL', self::EVENT_APP_URL);
    }

    protected function tearDown(): void
    {
        try {
            $this->stopBrowserAndServer();
        } finally {
            parent::tearDown();
        }
    }

    protected function onNotSuccessfulTest(Throwable $t): never
    {
        if ($this->serverLog !== '') {
            fwrite(STDERR, "\nLog of the served app:\n" . $this->serverLog . "\n");
        }

        parent::onNotSuccessfulTest($t);
    }

    protected function startServer(): void
    {
        $this->server = AppServer::start(
            $this->findOwnAddress(),
            $this->getRunTempPath() . '/' . self::DB_FILENAME,
            $this->getRunTempPath() . '/server.log',
            ['EVENT_APP_URL' => self::EVENT_APP_URL],
        );
    }

    protected function startBrowser(string $userAgent, bool $javascript): void
    {
        $options = new ChromeOptions();
        $options->addArguments([
            '--window-size=1280,1400',
            '--user-agent=' . $userAgent,
            // the page asks for fonts from other sites, the tests must not depend on them
            '--host-resolver-rules=MAP * ~NOTFOUND , EXCLUDE ' . $this->server()->host,
        ]);
        if ($javascript === false) {
            $options->setExperimentalOption('prefs', ['profile.managed_default_content_settings.javascript' => 2]);
        }

        $capabilities = DesiredCapabilities::chrome();
        $capabilities->setCapability(ChromeOptions::CAPABILITY, $options);
        $this->browser = RemoteWebDriver::create(
            $this->chromeUrl,
            $capabilities,
            self::SESSION_TIMEOUT_MS,
            self::SESSION_TIMEOUT_MS,
        );
    }

    protected function browser(): RemoteWebDriver
    {
        return $this->browser ?? throw new LogicException('The browser is not started');
    }

    protected function server(): AppServer
    {
        return $this->server ?? throw new LogicException('The server is not started');
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function logIn(App $app, Participant $participant): void
    {
        $loginToken = new LoginToken();
        $loginToken->token = bin2hex(random_bytes(16));
        $loginToken->user = $participant->getUserButNotNull();
        $loginToken->used = false;
        $this->getService($app, LoginTokenRepository::class)->persist($loginToken);

        $path = $this->urlFor($app, 'loginWithToken', $loginToken->user->event, ['token' => $loginToken->token]);
        $this->browser()->get($this->server()->url($path));
    }

    /**
     * @template T
     * @param callable(): (T|false|null) $condition
     * @return T
     */
    protected function waitUntil(callable $condition, string $message): mixed
    {
        return $this->browser()
            ->wait(self::WAIT_TIMEOUT_SECONDS, self::WAIT_INTERVAL_MS)
            ->until($condition, $message);
    }

    protected function waitForPath(string $path): void
    {
        $this->waitUntil(
            fn (): bool => $this->currentPath() === $path,
            'The browser did not get to ' . $path,
        );
    }

    protected function currentPath(): string
    {
        return (string)parse_url($this->browser()->getCurrentURL(), PHP_URL_PATH);
    }

    private function stopBrowserAndServer(): void
    {
        $browser = $this->browser;
        $this->browser = null;
        try {
            $browser?->quit();
        } finally {
            if ($this->server !== null) {
                $this->server->stop();
                $this->serverLog = $this->server->readLog();
                $this->server = null;
            }
        }
    }

    /** A UDP socket sends nothing when it opens, but it knows the address on the way to Chrome */
    private function findOwnAddress(): string
    {
        $chrome = parse_url($this->chromeUrl);
        if (isset($chrome['host'], $chrome['port']) === false) {
            throw new RuntimeException(self::CHROME_URL_VARIABLE . ' is not an address like http://chrome:4444');
        }

        $socket = @stream_socket_client('udp://' . $chrome['host'] . ':' . $chrome['port']);
        $name = $socket === false ? false : stream_socket_get_name($socket, false);
        // Chrome may still be starting in the other container
        if ($name === false || AppServer::waitForPort($chrome['host'], $chrome['port']) === false) {
            throw new RuntimeException('No way to Chrome at ' . $this->chromeUrl);
        }

        return substr($name, 0, (int)strrpos($name, ':'));
    }
}
