<?php

declare(strict_types=1);

namespace Tests;

use ArrayObject;
use Closure;
use DateTimeInterface;
use Dibi\Event as DibiEvent;
use InvalidArgumentException;
use kissj\ApiClient\ApiClient;
use kissj\ApiClient\ApiClientRepository;
use kissj\ApiClient\ApiClientType;
use kissj\Application\ApplicationGetter;
use kissj\Application\DateTimeUtils;
use kissj\Authorization\RefusalException;
use kissj\BankPayment\BankPayment;
use kissj\BankPayment\BankPaymentRepository;
use kissj\Deal\DealService;
use kissj\Device\DevicePairing;
use kissj\Device\DevicePairingRepository;
use kissj\Device\DevicePairingStatus;
use kissj\Device\DeviceSession;
use kissj\Device\DeviceSessionRepository;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\FlashMessages\FlashMessagesBySession;
use kissj\Mailer\MailerSettings;
use kissj\Order\ParticipantOrder;
use kissj\Order\ParticipantOrderRepository;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\Patrol\PatrolLeader;
use kissj\Participant\Patrol\PatrolLeaderRepository;
use kissj\Participant\Patrol\PatrolParticipant;
use kissj\Participant\Patrol\PatrolParticipantRepository;
use kissj\Participant\Troop\TroopLeader;
use kissj\Participant\Troop\TroopParticipant;
use kissj\Payment\Payment;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentService;
use kissj\Payment\PaymentStatus;
use kissj\Programme\ProgrammeSection;
use kissj\Programme\ProgrammeSectionRepository;
use kissj\Telemetry\MetricName;
use kissj\Telemetry\Metrics;
use kissj\User\User;
use kissj\User\UserLoginType;
use kissj\User\UserRepository;
use kissj\User\UserRole;
use kissj\User\UserService;
use kissj\User\UserStatus;
use LeanMapper\Connection;
use LogicException;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Monolog\Logger;
use Phinx\Console\PhinxApplication;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Slim\App;
use Slim\Interfaces\RouteInterface;
use Slim\Interfaces\RouteResolverInterface;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Headers;
use Slim\Psr7\Request;
use Slim\Psr7\Uri;
use Slim\Routing\RouteContext;
use Slim\Views\Twig;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\Event\SentMessageEvent;
use Symfony\Component\Mailer\EventListener\MessageLoggerListener;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tests\Support\FollowedRequest;
use Tests\Support\OpenApiResponseValidation;
use Throwable;
use Whoops\Run;

class AppTestCase extends TestCase
{
    public const string DB_FILENAME = 'db_tests.sqlite';
    public const string DB_TEMPLATE_FILENAME = 'db_template.sqlite';

    protected const string TIE_CODE_PATTERN = '/^[ABCDEFGHJKLMNOPQRSTUVWXYZ]{6}$/';

    // full clearTempFolder() wipe happens once per process: it clears stale same-pid
    // leftovers (pid reuse after a crash) before the first template snapshot exists;
    // later fresh inits must keep the template and the compiled DI container.
    // a process leading with getTestApp(false) migrates before the wipe, so its first
    // fresh init re-migrates once - accepted waste, semantics unharmed
    private static bool $runDirInitialized = false;
    private static int $programmeSectionCounter = 0;

    /** @var callable|null */
    private $originalErrorHandler = null;

    /** @var callable|null */
    private $originalExceptionHandler = null;

    // getTestApp() builds a brand-new DI container (and thus a new pg_connect()) every call;
    // nothing else ever closes them, so across the whole suite that exhausts Postgres's
    // max_connections. Track every connection a test creates and close it in tearDown().
    /** @var Connection[] */
    private array $connectionsToClose = [];

    /** @var array{container: ContainerInterface, eventId: int, originals: array<string, mixed>}|null */
    private ?array $mutatedEventRestore = null;

    /** @var array<int, array{container: ContainerInterface, original: array<string, mixed>|null}> */
    private array $apiClientRestores = [];

    /** @var array<string, string|null> */
    private array $originalEnv = [];

    private ?TestHandler $testLogHandler = null;

    /** @var list<array{level: Level, fragment: string}> */
    private array $expectedLogs = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->testLogHandler = null;
        $this->expectedLogs = [];

        // Save original handlers before test runs
        // Note: set_error_handler returns the previous handler
        $this->originalErrorHandler = set_error_handler(fn () => false);
        restore_error_handler();

        $this->originalExceptionHandler = set_exception_handler(fn () => null);
        restore_exception_handler();
    }

    protected function tearDown(): void
    {
        // Destroy session to ensure clean state between tests
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_unset();
            session_destroy();
        }

        $this->restoreMutatedEventFields();
        $this->restoreApiClients();
        $this->restoreEnv();

        // Restore original handlers after test completes
        // This cleans up any handlers registered by Whoops or other middleware
        while (true) {
            $current = set_error_handler(fn () => false);
            restore_error_handler();
            if ($current === $this->originalErrorHandler || $current === null) {
                break;
            }
            if (is_array($current) && $current[0] instanceof Run) {
                $current[0]->clearHandlers();
            }
            restore_error_handler();
        }

        while (true) {
            $current = set_exception_handler(fn () => null);
            restore_exception_handler();
            if ($current === $this->originalExceptionHandler || $current === null) {
                break;
            }
            restore_exception_handler();
        }

        foreach ($this->connectionsToClose as $connection) {
            if ($connection->isConnected()) {
                $connection->disconnect();
            }
        }
        $this->connectionsToClose = [];

        parent::tearDown();
    }

    protected function setEnv(string $name, string $value): void
    {
        if (array_key_exists($name, $this->originalEnv) === false) {
            $original = $_ENV[$name] ?? null;
            $this->originalEnv[$name] = is_string($original) ? $original : null;
        }
        $_ENV[$name] = $value;
    }

    private function restoreEnv(): void
    {
        foreach ($this->originalEnv as $name => $original) {
            if ($original === null) {
                unset($_ENV[$name]);
            } else {
                $_ENV[$name] = $original;
            }
        }
        $this->originalEnv = [];
    }

    /**
     * @return App<ContainerInterface>
     */
    protected function getTestApp(bool $freshInit = true): App
    {
        $this->selectDatabase();

        if ($freshInit) {
            if (!self::$runDirInitialized) {
                $this->clearTempFolder();
                self::$runDirInitialized = true;
            }

            // Properly destroy any active session before starting fresh
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_unset();
                session_destroy();
            }

            // Clear session superglobal
            $_SESSION = [];
        }

        $runTempPath = $this->getRunTempPath();
        if (!is_dir($runTempPath)) {
            mkdir($runTempPath, 0777, true);
        }

        // provide the db also when getTestApp(false) is a process's first call - the
        // per-process database does not exist yet
        if ($freshInit || $this->isDatabaseProvided($runTempPath) === false) {
            $this->provideCleanDatabase($runTempPath);
        }

        error_reporting((int)get_cfg_var('error_reporting'));
        $app = (new ApplicationGetter())->getApp(
            __DIR__ . '/',
            'env.testing',
            $this->getRunTempPath(),
        );

        $connection = $this->getService($app, Connection::class);
        $this->assertTestConnection($connection);
        $this->connectionsToClose[] = $connection;

        $this->getService($app, Logger::class)->setHandlers([$this->getTestLogHandler()]);
        $app->add(new OpenApiResponseValidation());

        return $app;
    }

    protected function getTestLogHandler(): TestHandler
    {
        return $this->testLogHandler ??= new TestHandler();
    }

    /**
     * @return list<array<mixed>>
     */
    protected function getLoggedContexts(string $message): array
    {
        return array_values(array_map(
            static fn (LogRecord $record): array => $record->context,
            array_filter(
                $this->getTestLogHandler()->getRecords(),
                static fn (LogRecord $record): bool => $record->message === $message,
            ),
        ));
    }

    protected function expectLog(Level $level, string $fragment): void
    {
        $this->expectedLogs[] = ['level' => $level, 'fragment' => $fragment];
    }

    protected function assertPostConditions(): void
    {
        parent::assertPostConditions();

        $records = $this->testLogHandler?->getRecords() ?? [];

        $undeclared = [];
        foreach ($records as $record) {
            if ($record->level->isLowerThan(Level::Warning) === false && $this->isDeclared($record) === false) {
                $undeclared[] = $record->level->name . ' ' . $record->message . ' '
                    . json_encode($record->context, JSON_THROW_ON_ERROR);
            }
        }
        if ($undeclared !== []) {
            self::fail("Undeclared log records (use expectLog()):\n" . implode("\n", $undeclared));
        }

        $unmatched = [];
        foreach ($this->expectedLogs as $expectation) {
            if (
                $this->testLogHandler?->hasRecordThatContains($expectation['fragment'], $expectation['level']) !== true
            ) {
                $unmatched[] = $expectation['level']->name . ' ' . $expectation['fragment'];
            }
        }
        if ($unmatched !== []) {
            self::fail("Expected log records never emitted:\n" . implode("\n", $unmatched));
        }
    }

    protected function onNotSuccessfulTest(Throwable $t): never
    {
        $lines = [];
        foreach ($this->testLogHandler?->getRecords() ?? [] as $record) {
            if ($record->level->isLowerThan(Level::Warning) === false) {
                $lines[] = $record->level->name . ' ' . $record->message . ' '
                    . json_encode($record->context, JSON_THROW_ON_ERROR);
            }
        }
        if ($lines !== []) {
            fwrite(STDERR, "\nCaptured log records:\n" . implode("\n", $lines) . "\n");
        }

        parent::onNotSuccessfulTest($t);
    }

    private function isDeclared(LogRecord $record): bool
    {
        foreach ($this->expectedLogs as $expectation) {
            if ($expectation['level'] === $record->level && str_contains($record->message, $expectation['fragment'])) {
                return true;
            }
        }

        return false;
    }

    protected function assertTestConnection(Connection $connection): void
    {
        if ($connection->getConfig('driver') !== 'sqlite') {
            throw new LogicException(
                'Functional tests must run on the per-test sqlite database, refusing to touch a real database.',
            );
        }
    }

    protected function isDatabaseProvided(string $runTempPath): bool
    {
        return file_exists($runTempPath . '/' . self::DB_FILENAME);
    }

    // clean database per init without paying the migration chain each time:
    // migrate once per process, snapshot, then clone the snapshot
    protected function provideCleanDatabase(string $runTempPath): void
    {
        $dbPath = $runTempPath . '/' . self::DB_FILENAME;
        $templatePath = $runTempPath . '/' . self::DB_TEMPLATE_FILENAME;

        // unlink instead of overwriting in place, so connections still open in a
        // previously booted app keep their own (old) inode
        if (!@unlink($dbPath) && file_exists($dbPath)) {
            throw new RuntimeException('unlink failed on ' . $dbPath);
        }

        // @: the template may vanish in a concurrent-prune race - fall through to migrating
        if (is_file($templatePath) && @copy($templatePath, $dbPath)) {
            return;
        }

        $this->runPhinx(['command' => 'migrate']);
        $this->seedSkautisAppId();

        if (!copy($dbPath, $templatePath)) {
            throw new RuntimeException('snapshotting the template database failed');
        }
    }

    private function seedSkautisAppId(): void
    {
        $app = (new ApplicationGetter())->getApp(
            __DIR__ . '/',
            'env.testing',
            $this->getRunTempPath(),
        );
        $this->getService($app, Logger::class)->setHandlers([new TestHandler()]);
        $eventRepository = $this->getService($app, EventRepository::class);
        $event = $eventRepository->findBySlug('test-event-slug')
            ?? throw new RuntimeException('Seed event test-event-slug not found - did migrations run?');
        $event->skautisAppId = 'test-skautis-app-id';
        $eventRepository->persist($event);
        $this->getService($app, Connection::class)->disconnect();
    }

    /**
     * @param array<string, string> $arguments
     */
    protected function runPhinx(array $arguments): string
    {
        $this->assertTestMigrationTarget();

        $phinx = new PhinxApplication();
        $phinx->setAutoExit(false);
        $phinxOutput = new BufferedOutput();
        $exitCode = $phinx->run(
            new ArrayInput($arguments + ['--configuration' => __DIR__ . '/phinxConfiguration.php']),
            $phinxOutput,
        );
        $output = $phinxOutput->fetch();
        if ($exitCode !== 0) {
            throw new RuntimeException('phinx run failed: ' . $output);
        }

        return $output;
    }

    protected function assertTestMigrationTarget(): void
    {
        // tripwire: if the DB_TYPE force-set in forceSqliteDbType() is ever removed or reordered,
        // fail before phinx applies DDL to a real database; under a config-driven
        // phpunit run the phpunit.xml env force makes this unreachable - it guards
        // config-less invocations (custom -c, IDE runners)
        if ($_ENV['DB_TYPE'] !== 'sqlite') {
            throw new LogicException('Test migrations must run on sqlite, refusing to migrate a real database.');
        }
    }

    protected function selectDatabase(): void
    {
        $this->forceSqliteDbType();
    }

    // the container env pins DB_TYPE=postgresql and phpdotenv never overrides
    // existing vars - force sqlite for both phinx and the app connection;
    // DATABASE_PATH keeps Settings.php and tests/phinxConfiguration.php pointed
    // at the same per-process file instead of deriving it twice.
    // do not inline into getTestApp(): the pre-migration tripwire relies on this
    // assignment being statically opaque, or PHPStan flags it as dead code
    private function forceSqliteDbType(): void
    {
        $_ENV['DB_TYPE'] = 'sqlite';
        $_ENV['DATABASE_PATH'] = $this->getRunTempPath() . '/' . self::DB_FILENAME;
    }

    // per-process dir so concurrent suite runs in one checkout cannot clobber
    // each other's sqlite database or compiled DI container;
    // tests/phinxConfiguration.php derives the same path from getmypid()
    protected function getRunTempPath(): string
    {
        return __DIR__ . '/temp/run_' . (int)getmypid();
    }

    /**
     * @param array<string,string|array<string>> $body
     * @param array<string,string> $serverParams
     * @param array<string,string> $cookies
     */
    protected function createRequest(
        string $path,
        string $method = 'GET',
        array $body = [],
        array $serverParams = [],
        array $cookies = [],
    ): Request {
        $uri = new Uri('', '', 80, $path);
        $handle = fopen('php://temp', 'wb+');
        if ($handle === false) {
            throw new RuntimeException('opening php://temp failed');
        }

        $stream = (new StreamFactory())->createStreamFromResource($handle);

        $request = new Request($method, $uri, new Headers(), $cookies, $serverParams, $stream);

        if (count($body) > 0) {
            return $request->withParsedBody($body);
        }

        return $request;
    }

    protected function createApiRequest(string $path, string $apiKey, string $method = 'GET'): ServerRequestInterface
    {
        return $this->createRequest($path, $method)->withHeader('Authorization', 'Bearer ' . $apiKey);
    }

    protected function createPairingStartRequest(string $apiKey, ?string $deviceId = null): ServerRequestInterface
    {
        $request = $this->createApiRequest('/v3/device/pairing/start', $apiKey, 'POST');
        $request->getBody()->write(json_encode(
            ['deviceId' => $deviceId ?? bin2hex(random_bytes(32))],
            JSON_THROW_ON_ERROR,
        ));

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    protected function decodeJson(ResponseInterface $response): array
    {
        $body = json_decode((string)$response->getBody(), true);
        self::assertIsArray($body);

        /** @var array<string, mixed> $body */
        return $body;
    }

    /**
     * @param App<ContainerInterface> $app
     * @return ArrayObject<int, string>
     */
    protected function attachQueryCounter(App $app): ArrayObject
    {
        /** @var ArrayObject<int, string> $queryCounter */
        $queryCounter = new ArrayObject();
        $this->getService($app, Connection::class)->onEvent[] = static function (DibiEvent $dibiEvent) use (
            $queryCounter,
        ): void {
            if (($dibiEvent->type & DibiEvent::QUERY) !== 0) {
                $queryCounter->append($dibiEvent->sql);
            }
        };

        return $queryCounter;
    }

    /**
     * @param App<ContainerInterface> $app
     * @param ArrayObject<int, string> $queryCounter
     */
    protected function countQueriesOf(App $app, ArrayObject $queryCounter, ServerRequestInterface $request): int
    {
        $queryCountBefore = $queryCounter->count();
        $app->handle($request);

        return $queryCounter->count() - $queryCountBefore;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function authorizeEventForApi(App $app, string $slug, string $apiKey): Event
    {
        $event = $this->getService($app, EventRepository::class)->findBySlug($slug)
            ?? throw new LogicException('seeded event ' . $slug . ' not found');
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, $apiKey);

        return $event;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function createDevicePairing(
        App $app,
        Event $event,
        ?string $userCode = null,
        DevicePairingStatus $status = DevicePairingStatus::Pending,
        ?DateTimeInterface $expiresAt = null,
        ?string $deviceId = null,
    ): DevicePairing {
        $pairing = new DevicePairing();
        $pairing->event = $event;
        $pairing->deviceId = $deviceId ?? bin2hex(random_bytes(32));
        $pairing->deviceCode = bin2hex(random_bytes(16));
        $pairing->userCode = $userCode ?? str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $pairing->status = $status;
        $pairing->participant = null;
        $pairing->expiresAt = $expiresAt ?? DateTimeUtils::getDateTime('+1 hour');
        $pairing->lastPolledAt = null;
        $this->getService($app, DevicePairingRepository::class)->persist($pairing);

        return $pairing;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function createDeviceSession(
        App $app,
        Participant $participant,
        ?string $token = null,
        ?DateTimeInterface $expiresAt = null,
    ): DeviceSession {
        $session = new DeviceSession();
        $session->participant = $participant;
        $session->tokenHash = DeviceSession::hashToken($token ?? bin2hex(random_bytes(32)));
        $session->expiresAt = $expiresAt ?? DateTimeUtils::getDateTime('+6 months');
        $this->getService($app, DeviceSessionRepository::class)->persist($session);

        return $session;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function createPaidIstOnEvent(App $app, Event $event, string $nickname): Participant
    {
        $participant = $this->createParticipantWithRole($app->getContainer(), 'ist', $event);
        $participant->nickname = $nickname;
        $this->getService($app, ParticipantRepository::class)->persist($participant);

        $user = $participant->getUserButNotNull();
        $user->status = UserStatus::Paid;
        $this->getService($app, UserRepository::class)->persist($user);

        return $participant;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function createPatrolMemberOnEvent(App $app, Event $event, string $nickname): PatrolParticipant
    {
        $leaderParticipant = $this->createParticipantWithRole($app->getContainer(), 'pl', $event);
        $leaderUser = $leaderParticipant->getUserButNotNull();
        $leaderUser->status = UserStatus::Paid;
        $this->getService($app, UserRepository::class)->persist($leaderUser);

        $member = new PatrolParticipant();
        $member->patrolLeader = $this->getService($app, PatrolLeaderRepository::class)->get($leaderParticipant->id);
        $member->firstName = 'Member';
        $member->lastName = 'Of Patrol';
        $member->nickname = $nickname;
        $this->getService($app, PatrolParticipantRepository::class)->persist($member);

        return $member;
    }

    protected function fillPlaceholders(string $pattern): string
    {
        $withEvent = preg_replace('/\{eventSlug(:[^}]+)?\}/', 'test-event-slug', $pattern)
            ?? throw new LogicException('eventSlug replacement failed on ' . $pattern);
        $withAlternatives = preg_replace('/\{\w+:(\w+)(\|\w+)*\}/', '$1', $withEvent)
            ?? throw new LogicException('alternatives replacement failed on ' . $pattern);
        $filled = preg_replace('/\{[^}]+\}/', '1', $withAlternatives)
            ?? throw new LogicException('placeholder replacement failed on ' . $pattern);

        return str_replace(['[', ']'], '', $filled);
    }

    protected function findRouteMismatch(
        RouteResolverInterface $routeResolver,
        RouteInterface $route,
        string $method,
        string $path,
        string $label,
    ): ?string {
        $resolvedIdentifier = $routeResolver->computeRoutingResults($path, $method)->getRouteIdentifier();
        if ($resolvedIdentifier !== $route->getIdentifier()) {
            return sprintf('%s: path resolves to route %s instead', $label, $resolvedIdentifier ?? 'none');
        }

        return null;
    }

    protected function clearTempFolder(): void
    {
        $files = glob(__DIR__ . '/temp/*'); // skipping hidden files
        if ($files === false) {
            throw new RuntimeException('glob function fails');
        }

        foreach ($files as $file) {
            if (is_file($file)) {
                // tolerant: a concurrent suite run may have deleted it already
                if (!@unlink($file) && file_exists($file)) {
                    throw new RuntimeException('unlink failed on ' . $file);
                }
            }
            // prune run dirs left by crashed suites; live pids mark concurrent runs
            // (Linux-only /proc check - tests always run in the Linux dev container)
            if (is_dir($file) && str_starts_with(basename($file), 'run_')) {
                $pid = (int)substr(basename($file), 4);
                // /proc pids are namespace-local (host vs container runs), so a dead-looking
                // pid may belong to a live foreign run - also require the dir to look abandoned
                // @: the dir may vanish between glob() and here in a concurrent prune
                $mtime = @filemtime($file);
                $looksAbandoned = $mtime !== false && $mtime < time() - 3600;
                if ($pid !== (int)getmypid() && !file_exists('/proc/' . $pid) && $looksAbandoned) {
                    $this->removeDirWithFiles($file);
                }
            }
        }

        // recreation happens in getTestApp, which ensures the dir on both init paths
        $runTempPath = $this->getRunTempPath();
        if (is_dir($runTempPath)) {
            $this->removeDirWithFiles($runTempPath);
        }

        // Ensure mpdf temp directory exists (required by mpdf library)
        $mpdfTempDir = __DIR__ . '/temp/mpdf/mpdf';
        if (!is_dir($mpdfTempDir)) {
            mkdir($mpdfTempDir, 0777, true);
        }
    }

    // tolerant deletion: two concurrent suites may prune the same stale dir at once;
    // scandir instead of glob because glob skips dotfiles
    protected function removeDirWithFiles(string $dir): void
    {
        $entries = @scandir($dir);
        if ($entries === false) {
            if (!is_dir($dir)) {
                return; // pruned by a concurrent suite run
            }

            throw new RuntimeException('scandir failed on ' . $dir);
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirWithFiles($path);
                continue;
            }

            if (!@unlink($path) && file_exists($path)) {
                throw new RuntimeException('unlink failed on ' . $path);
            }
        }

        if (!@rmdir($dir) && is_dir($dir)) {
            throw new RuntimeException('rmdir failed on ' . $dir);
        }
    }

    /**
     * @template T of object
     * @param App<ContainerInterface> $app
     * @param class-string<T> $service
     * @return T
     */
    protected function getService(App $app, string $service): object
    {
        $instance = $app->getContainer()->get($service);
        self::assertInstanceOf($service, $instance);

        return $instance;
    }

    protected function getSmallTestEvent(EventRepository $eventRepository): Event
    {
        return $eventRepository->findBySlug('test-event-small')
            ?? $this->createTestEventFromDefault($eventRepository, 'test-event-small');
    }

    protected function getTestSlugEvent(EventRepository $eventRepository): Event
    {
        return $eventRepository->findBySlug('test-slug')
            ?? $this->createTestEventFromDefault($eventRepository, 'test-slug');
    }

    /**
     * Several food-stats/export tests were written against the shared dev database's
     * 'obrok37' fixture and pin its event type (Czech is EventTypeObrok's first language and test
     * requests send no Accept-Language, so those tests can assert Czech text). Clone-and-relabel
     * like the helpers above, but also flip event_type - it has no entity setter (see
     * createTestEventFromDefault) so that needs the same raw-SQL route as setEventType().
     *
     * @param App<ContainerInterface> $app
     */
    protected function getObrokTestEvent(App $app): Event
    {
        return $this->getTypedTestEvent($app, 'obrok', 'obrok37');
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function getNavigamusTestEvent(App $app): Event
    {
        return $this->getTypedTestEvent($app, 'navigamus', 'navigamus37');
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function getTypedTestEvent(App $app, string $eventType, string $slug): Event
    {
        $eventRepository = $this->getService($app, EventRepository::class);
        $event = $eventRepository->findBySlug($slug);
        if ($event !== null) {
            return $event;
        }

        $newEvent = $this->createTestEventFromDefault($eventRepository, $slug);
        $this->setEventType($app->getContainer(), $eventType, $slug);

        return $eventRepository->get($newEvent->id);
    }

    /**
     * Obrok-typed event dated in the future - owner ticket transfer is gated on both the event type
     * and startDay, and the seeded event started in 2021.
     *
     * @param App<ContainerInterface> $app
     */
    protected function getOwnerTransferEvent(App $app): Event
    {
        $event = $this->getObrokTestEvent($app);
        $this->mutateEventForTest($app->getContainer(), $event, [
            'startDay' => DateTimeUtils::getDateTime('+1 month'),
        ]);

        return $event;
    }

    // Event::getData() also picks up computed pseudo-properties (eventType, availableRoles,
    // logoInBase64, ...) that are derived by a getter method with no matching setter -
    // assigning those back to a new Event throws. Whitelist to the columns Event actually
    // stores, mirrored from the class's @property list (minus id, which is auto-assigned).
    private const array CLONABLE_EVENT_FIELDS = [
        'slug', 'readableName', 'webUrl', 'dataProtectionUrl', 'contactEmail', 'logoUrl',
        'accountNumber', 'iban', 'swift', 'prefixVariableSymbol', 'constantSymbol',
        'automaticPaymentPairing', 'bankSlug', 'bankApiKey', 'defaultPrice', 'currency',
        'allowPatrols', 'maximalClosedPatrolsCount', 'minimalPatrolParticipantsCount',
        'maximalPatrolParticipantsCount',
        'allowIsts', 'maximalClosedIstsCount',
        'allowGuests', 'maximalClosedGuestsCount', 'guestPrice',
        'allowOrganizingTeam', 'maximalClosedOrganizingTeamCount', 'organizingTeamPrice',
        'organizingTeamRegistrationToken',
        'allowTechnicalTeams', 'technicalTeamPrice', 'technicalTeamRegistrationToken',
        'allowTroops', 'maximalClosedTroopLeadersCount', 'maximalClosedTroopParticipantsCount',
        'minimalTroopParticipantsCount', 'maximalTroopParticipantsCount',
        'maximalClosedParticipantsCount',
        'startRegistration', 'startDay', 'endDay',
        'emailFrom', 'emailFromName',
        // emailBccFrom is deliberately excluded: Event's naming convention maps it to column
        // email_bcc_from, but the migration that added it actually named the column
        // email_from_bcc - a pre-existing mismatch (see Mailer.php:263) that breaks any write
        // to this property. Out of scope for the test harness; every clone leaves it null,
        // which is fine since none of these fixtures exercise bcc mail.
        'skautisAppId',
    ];

    // migrations only ever seed one event (slug test-event-slug, id 1); under the
    // shared dev postgres, extra slugs like test-event-small/test-slug were created
    // by hand once. Per-process sqlite starts from a bare migration, so clone the
    // seeded event's fields instead of requiring manual fixture setup per process.
    private function createTestEventFromDefault(EventRepository $eventRepository, string $slug): Event
    {
        $defaultEvent = $eventRepository->findBySlug('test-event-slug');
        if ($defaultEvent === null) {
            throw new RuntimeException('Seed event test-event-slug not found - did migrations run?');
        }

        $data = $defaultEvent->getData(self::CLONABLE_EVENT_FIELDS);
        $data['slug'] = $slug;
        $data['readableName'] = $slug;

        $newEvent = new Event($data);
        $eventRepository->persist($newEvent);

        // persist() does not backfill columns the entity never touched (like event_type,
        // left to its DB default) into the in-memory row - later code reading them via
        // getEventType()/getData() then hits "Missing 'event_type' column". Re-fetching
        // forces a real row read so every column is materialised.
        return $eventRepository->get($newEvent->id);
    }

    protected function resetEventToDefault(ContainerInterface $container, string $slug = 'test-event-slug'): void
    {
        $this->ensureEventExists($container, $slug);

        /** @var Connection $connection */
        $connection = $container->get(Connection::class);
        $connection->query('UPDATE event SET event_type = %s WHERE slug = %s', 'default', $slug);
    }

    protected function setEventType(
        ContainerInterface $container,
        string $eventType,
        string $slug,
    ): void {
        $this->ensureEventExists($container, $slug);

        /** @var Connection $connection */
        $connection = $container->get(Connection::class);
        $connection->query('UPDATE event SET event_type = %s WHERE slug = %s', $eventType, $slug);
    }

    // under the shared dev postgres, slugs like test-slug were long-lived fixtures created
    // by hand, so tests could freely flip their event_type before ever fetching the event.
    // Per-process sqlite starts empty, so that same call order would silently update zero
    // rows and then have getTestSlugEvent()/getSmallTestEvent() clone a fresh 'default' one
    // over it - create the row first so the UPDATE has something to land on.
    private function ensureEventExists(ContainerInterface $container, string $slug): void
    {
        /** @var EventRepository $eventRepository */
        $eventRepository = $container->get(EventRepository::class);
        if ($eventRepository->findBySlug($slug) === null) {
            $this->createTestEventFromDefault($eventRepository, $slug);
        }
    }

    /**
     * Mutates event fields for one test and remembers the originals; tearDown() reverts them,
     * so the shared dev database keeps its state between runs.
     *
     * @param array<string, mixed> $fields field name => new value
     */
    protected function mutateEventForTest(ContainerInterface $container, Event $event, array $fields): void
    {
        if ($this->mutatedEventRestore !== null && $this->mutatedEventRestore['eventId'] !== $event->id) {
            throw new LogicException('mutateEventForTest supports only one event per test');
        }

        $originals = $this->mutatedEventRestore['originals'] ?? [];
        $currentData = $event->getData();
        foreach (array_keys($fields) as $field) {
            if (!array_key_exists($field, $originals)) {
                $originals[$field] = $currentData[$field] ?? null;
            }
        }
        $event->assign($fields);

        /** @var EventRepository $eventRepository */
        $eventRepository = $container->get(EventRepository::class);
        $eventRepository->persist($event);

        $this->mutatedEventRestore = [
            'container' => $container,
            'eventId' => $event->id,
            'originals' => $originals,
        ];
    }

    protected function restoreMutatedEventFields(): void
    {
        if ($this->mutatedEventRestore === null) {
            return;
        }

        /** @var EventRepository $eventRepository */
        $eventRepository = $this->mutatedEventRestore['container']->get(EventRepository::class);
        $event = $eventRepository->get($this->mutatedEventRestore['eventId']);
        $event->assign($this->mutatedEventRestore['originals']);
        $eventRepository->persist($event);
        $this->mutatedEventRestore = null;
    }

    /**
     * Replaces the client of the event and type, or inserts one; tearDown() restores or deletes it.
     */
    protected function createApiClientForTest(
        ContainerInterface $container,
        Event $event,
        ApiClientType $type,
        string $key,
        ?DateTimeInterface $validUntil = null,
    ): ApiClient {
        /** @var ApiClientRepository $apiClientRepository */
        $apiClientRepository = $container->get(ApiClientRepository::class);
        $apiClient = $apiClientRepository->findByEventAndType($event, $type);
        if ($apiClient === null) {
            $apiClient = new ApiClient();
            $apiClient->event = $event;
            $apiClient->clientType = $type;
            $original = null;
        } else {
            $original = ['key' => $apiClient->key, 'validUntil' => $apiClient->validUntil];
        }

        $apiClient->key = $key;
        $apiClient->validUntil = $validUntil;
        $apiClientRepository->persist($apiClient);

        if (array_key_exists($apiClient->id, $this->apiClientRestores) === false) {
            $this->apiClientRestores[$apiClient->id] = ['container' => $container, 'original' => $original];
        }

        return $apiClient;
    }

    protected function restoreApiClients(): void
    {
        foreach ($this->apiClientRestores as $apiClientId => $restore) {
            /** @var ApiClientRepository $apiClientRepository */
            $apiClientRepository = $restore['container']->get(ApiClientRepository::class);
            $apiClient = $apiClientRepository->findOneBy(['id' => $apiClientId]);
            if ($apiClient === null) {
                continue;
            }

            if ($restore['original'] === null) {
                $apiClientRepository->delete($apiClient);
            } else {
                $apiClient->assign($restore['original']);
                $apiClientRepository->persist($apiClient);
            }
        }
        $this->apiClientRestores = [];
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function openProgrammeEnrolmentWindow(App $app, string $slug = 'test-event-slug'): void
    {
        $event = $this->getService($app, EventRepository::class)->getOneBy(['slug' => $slug]);
        $this->mutateEventForTest($app->getContainer(), $event, [
            'programmeEnrolmentStart' => DateTimeUtils::getDateTime('-1 hour'),
            'programmeEnrolmentEnd' => DateTimeUtils::getDateTime('+1 hour'),
        ]);
    }

    protected function createPaidIst(ContainerInterface $container, string $firstName, string $lastName): Participant
    {
        return $this->createIst($container, $firstName, $lastName, UserStatus::Paid);
    }

    protected function createOpenIst(ContainerInterface $container, string $firstName, string $lastName): Participant
    {
        return $this->createIst($container, $firstName, $lastName, UserStatus::Open);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function createFinancesPayment(
        App $app,
        Event $event,
        PaymentStatus $status,
        string $price,
        ?string $paidAt = null,
        string $currency = 'Kč',
        string $scarf = Participant::SCARF_NO,
        ?Participant $participant = null,
    ): Payment {
        $userService = $this->getService($app, UserService::class);
        $participantRepository = $this->getService($app, ParticipantRepository::class);
        $paymentRepository = $this->getService($app, PaymentRepository::class);

        if ($participant === null) {
            $email = 'finances-' . bin2hex(random_bytes(4)) . '@example.com';
            $user = $userService->registerEmailUser($email, $event);
            $participant = $userService->createParticipantSetRole($user, 'ist');
            $participant->scarf = $scarf;
            $participantRepository->persist($participant);
        }

        $payment = new Payment();
        $payment->participant = $participant;
        $payment->status = $status;
        $payment->price = $price;
        $payment->currency = $currency;
        $payment->variableSymbol = (string)random_int(1000000000, 9999999999);
        $payment->purpose = 'event fee';
        $payment->accountNumber = '';
        $payment->iban = '';
        $payment->swift = '';
        $payment->constantSymbol = '';
        $payment->note = '';
        $payment->due = DateTimeUtils::getDateTime('+14 days');
        if ($paidAt !== null) {
            $payment->paidAt = DateTimeUtils::getDateTime($paidAt);
        }
        $paymentRepository->persist($payment);

        return $payment;
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $query
     */
    protected function renderDashboardBody(Participant $participant, array $headers = [], array $query = []): string
    {
        $_SESSION['user'] = ['id' => $participant->getUserButNotNull()->id];
        session_write_close();

        $app = $this->getTestApp(false);
        $event = $participant->getUserButNotNull()->event;
        $request = $this->createRequest('/v2/event/' . $event->slug . '/participant/dashboard')
            ->withHeader('X-Forwarded-Proto', 'https');
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        $response = $app->handle(
            $request->withUri($request->getUri()->withQuery(http_build_query($query)))->withQueryParams($query),
        );

        self::assertSame(200, $response->getStatusCode());

        return (string)$response->getBody();
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function finishTraining(App $app, Participant $participant): void
    {
        $this->getService($app, DealService::class)->obtainDeal($participant, 'sfh');
        $this->getService($app, DealService::class)
            ->markAsDoneByAdmin($this->getFreshParticipant($app, $participant), 'sfh');
    }

    protected function cardBody(string $body, string $id): string
    {
        $start = strpos($body, 'id="' . $id . '"');
        self::assertNotFalse($start, $id . ' is missing');
        $positions = array_filter(
            array_map(
                static fn (string $marker): int|false => strpos($body, $marker, $start + 1),
                ['<div class="card"', '<div class="card ', '</main>'],
            ),
            static fn (int|false $position): bool => $position !== false,
        );
        $end = $positions === [] ? strlen($body) : min($positions);

        return substr($body, $start, $end - $start);
    }

    protected function createProgrammeSection(
        ContainerInterface $container,
        Event $event,
        ?string $name = null,
        bool $isRequired = false,
    ): ProgrammeSection {
        $sectionRepository = $container->get(ProgrammeSectionRepository::class);
        if ($sectionRepository instanceof ProgrammeSectionRepository === false) {
            throw new LogicException('ProgrammeSectionRepository is not wired');
        }

        $section = new ProgrammeSection();
        $section->event = $event;
        $section->name = $name ?? 'section ' . ++self::$programmeSectionCounter;
        $section->description = null;
        $section->isRequired = $isRequired;
        $section->sortOrder = count($sectionRepository->findForEvent($event));
        $sectionRepository->persist($section);

        return $section;
    }

    /**
     * @param App<ContainerInterface> $app
     * @return list<ParticipantOrder> newest first
     */
    protected function ordersOf(App $app, Event $event): array
    {
        return $this->getService($app, ParticipantOrderRepository::class)->findForEvent($event);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function payNewestOrder(App $app, Event $event): void
    {
        $this->getService($app, PaymentService::class)->confirmPayment($this->ordersOf($app, $event)[0]->payment);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function assertPaidAndNewerWaitingOrderSettled(App $app, Event $event): void
    {
        $orders = $this->ordersOf($app, $event);
        self::assertCount(2, $orders);
        self::assertSame('cancelled', $orders[0]->getStatus()->value);
        self::assertSame('canceled', $orders[0]->payment->status->value);
        self::assertSame('toRefund', $orders[1]->getStatus()->value);
        self::assertSame('paid', $orders[1]->payment->status->value);
    }

    protected function createBankPayment(
        BankPaymentRepository $repository,
        Event $event,
        ?string $bankId = null,
    ): BankPayment {
        $bankPayment = new BankPayment();
        $bankPayment->event = $event;
        $bankPayment->bankId = $bankId ?? bin2hex(random_bytes(4));
        $bankPayment->status = BankPayment::STATUS_FRESH;
        $repository->persist($bankPayment);

        return $bankPayment;
    }

    /**
     * Listens on the app's real event dispatcher for Symfony Mailer's post-send event, so tests can assert
     * which addresses actually got a mail without mocking the mailer itself.
     *
     * @param App<ContainerInterface> $app
     * @return ArrayObject<int, string>
     */
    protected function captureSentMessageRecipients(App $app): ArrayObject
    {
        /** @var ArrayObject<int, string> $recipients */
        $recipients = new ArrayObject();
        $dispatcher = $this->getService($app, EventDispatcherInterface::class);
        $dispatcher->addListener(
            SentMessageEvent::class,
            static function (SentMessageEvent $event) use ($recipients): void {
                foreach ($event->getMessage()->getEnvelope()->getRecipients() as $recipient) {
                    $recipients[] = $recipient->getAddress();
                }
            },
        );

        return $recipients;
    }

    /**
     * @param App<ContainerInterface> $app
     * @param Closure(): mixed $send
     * @return list<TemplatedEmail>
     */
    protected function captureEmails(App $app, Closure $send): array
    {
        $messageLogger = new MessageLoggerListener();
        $this->getService($app, EventDispatcherInterface::class)->addSubscriber($messageLogger);

        $send();

        $emails = [];
        foreach ($messageLogger->getEvents()->getEvents() as $event) {
            $message = $event->getMessage();
            self::assertInstanceOf(TemplatedEmail::class, $message);
            $emails[] = $message;
        }

        return $emails;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function failSending(
        App $app,
        RuntimeException|InvalidArgumentException $failure,
        ?string $onlyToEmail = null,
    ): void {
        $this->getService($app, EventDispatcherInterface::class)->addListener(
            MessageEvent::class,
            static function (MessageEvent $messageEvent) use ($failure, $onlyToEmail): void {
                if (
                    $onlyToEmail === null
                    || $messageEvent->getEnvelope()->getRecipients()[0]->getAddress() === $onlyToEmail
                ) {
                    throw $failure;
                }
            },
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function initializeMailerSettings(App $app, Event $event): void
    {
        $mailerSettings = $this->getService($app, MailerSettings::class);
        $mailerSettings->setEvent($event);
        $mailerSettings->setFullUrlLink('http://test.example.com/v2/event/' . $event->slug);

        $view = $this->getService($app, Twig::class);
        $view->getEnvironment()->addGlobal('event', $event);
    }

    // $event defaults to the test-slug event, $email to a unique throwaway address
    protected function createParticipantWithRole(
        ContainerInterface $container,
        string $role,
        ?Event $event = null,
        ?string $email = null,
    ): Participant {
        /** @var UserService $userService */
        $userService = $container->get(UserService::class);
        /** @var EventRepository $eventRepository */
        $eventRepository = $container->get(EventRepository::class);

        $user = $userService->registerEmailUser(
            $email ?? $role . '-' . bin2hex(random_bytes(6)) . '@example.com',
            $event ?? $this->getTestSlugEvent($eventRepository),
        );

        return $userService->createParticipantSetRole($user, $role);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function getFreshParticipant(App $app, Participant $participant): Participant
    {
        return $this->getService($app, ParticipantRepository::class)->getOneBy(['id' => $participant->id]);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function fetchDeletedAt(App $app, string $table, int $id): mixed
    {
        return $this->getService($app, Connection::class)->fetchSingle(
            'SELECT deleted_at FROM %n WHERE id = %i',
            $table,
            $id,
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function tieToPatrol(App $app, Participant $member, Participant $leader): void
    {
        $freshMember = $this->getFreshParticipant($app, $member);
        self::assertInstanceOf(PatrolParticipant::class, $freshMember);
        $freshLeader = $this->getFreshParticipant($app, $leader);
        self::assertInstanceOf(PatrolLeader::class, $freshLeader);
        $freshMember->patrolLeader = $freshLeader;
        $this->getService($app, ParticipantRepository::class)->persist($freshMember);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function tieToTroop(App $app, Participant $member, Participant $leader): void
    {
        $freshMember = $this->getFreshParticipant($app, $member);
        self::assertInstanceOf(TroopParticipant::class, $freshMember);
        $freshLeader = $this->getFreshParticipant($app, $leader);
        self::assertInstanceOf(TroopLeader::class, $freshLeader);
        $freshMember->troopLeader = $freshLeader;
        $this->getService($app, ParticipantRepository::class)->persist($freshMember);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function getTroopEvent(App $app): Event
    {
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $this->mutateEventForTest($app->getContainer(), $event, ['allowTroops' => true]);
        $this->initializeMailerSettings($app, $event);

        return $event;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function troopLeaderIdOf(App $app, Participant $participant): ?int
    {
        $fresh = $this->getFreshParticipant($app, $participant);
        self::assertInstanceOf(TroopParticipant::class, $fresh);

        return $fresh->troopLeader?->id;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function createSubcampParticipant(
        App $app,
        Event $event,
        string $role,
        ?string $subcamp,
        UserStatus $status,
    ): Participant {
        $participant = $this->createParticipantWithRole($app->getContainer(), $role, $event);
        $participant->subcamp = $subcamp;
        $this->getService($app, ParticipantRepository::class)->persist($participant);
        $user = $participant->getUserButNotNull();
        $user->status = $status;
        $this->getService($app, UserRepository::class)->persist($user);

        return $participant;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function createTroopMember(
        App $app,
        Event $event,
        Participant $leader,
        ?string $ownSubcamp = null,
    ): Participant {
        $member = $this->createSubcampParticipant($app, $event, 'tp', $ownSubcamp, UserStatus::Paid);
        $this->tieToTroop($app, $member, $leader);

        return $member;
    }

    private function createIst(
        ContainerInterface $container,
        string $firstName,
        string $lastName,
        UserStatus $status,
    ): Participant {
        /** @var UserRepository $userRepository */
        $userRepository = $container->get(UserRepository::class);
        /** @var ParticipantRepository $participantRepository */
        $participantRepository = $container->get(ParticipantRepository::class);

        $email = 'ist-' . $status->value . '-' . bin2hex(random_bytes(6)) . '@example.com';
        $participant = $this->createParticipantWithRole($container, 'ist', email: $email);
        $participant->firstName = $firstName;
        $participant->lastName = $lastName;
        $participantRepository->persist($participant);

        $user = $participant->getUserButNotNull();
        $user->status = $status;
        $userRepository->persist($user);

        return $participant;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function createAdminUser(App $app, UserRole $role = UserRole::Admin): User
    {
        $userRepository = $this->getService($app, UserRepository::class);
        $eventRepository = $this->getService($app, EventRepository::class);
        $testEvent = $eventRepository->get(1);

        $user = new User();
        $user->event = $testEvent;
        $user->role = $role;
        $user->email = $role->value . '@example.com';
        $user->loginType = UserLoginType::Email;
        $userRepository->persist($user);

        return $user;
    }

    /**
     * @param App<ContainerInterface> $app
     * @return App<ContainerInterface>
     */
    protected function loginAdminForEvent(App $app, Event $event, UserRole $role = UserRole::Admin): App
    {
        $userRepository = $this->getService($app, UserRepository::class);
        $adminUser = $this->createAdminUser($app, $role);
        $adminUser->status = UserStatus::Open;
        $adminUser->event = $event;
        $userRepository->persist($adminUser);

        $_SESSION['user'] = ['id' => $adminUser->id];

        return $this->getTestApp(false);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function createUser(App $app, Event $event, UserStatus $status): User
    {
        $user = new User();
        $user->event = $event;
        $user->role = UserRole::Participant;
        $user->email = 'status-user-' . uniqid('', true) . '@example.com';
        $user->loginType = UserLoginType::Email;
        $user->status = $status;
        $this->getService($app, UserRepository::class)->persist($user);

        return $user;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function createRoutedUserRequest(App $app, Event $event, ?User $user): ServerRequestInterface
    {
        $path = '/v2/event/' . $event->slug . '/participant/dashboard';

        $request = $this->createRequest($path)
            ->withAttribute(RouteContext::ROUTE_PARSER, $app->getRouteCollector()->getRouteParser())
            ->withAttribute(
                RouteContext::ROUTING_RESULTS,
                $app->getRouteResolver()->computeRoutingResults($path, 'GET'),
            )
            ->withAttribute('event', $event);

        if ($user !== null) {
            $request = $request->withAttribute('user', $user);
        }

        return $request;
    }

    protected function requestFollowingRedirects(
        ServerRequestInterface $request,
        int $maxRedirects = 3,
    ): FollowedRequest {
        $paths = [$request->getUri()->getPath()];
        $shownMessages = $this->flashMessagesInSession();
        $response = $this->getTestApp(false)->handle($request);

        while ($response->getStatusCode() === 302 && count($paths) <= $maxRedirects) {
            $path = (string)parse_url($response->getHeaderLine('Location'), PHP_URL_PATH);
            $paths[] = $path;
            $shownMessages = $this->flashMessagesInSession();
            $response = $this->getTestApp(false)->handle($this->createRequest($path));
        }

        return new FollowedRequest($response, $paths, $shownMessages);
    }

    /**
     * @return list<array{type: string, message: string}>
     */
    private function flashMessagesInSession(): array
    {
        $messages = $_SESSION['flashMessages'] ?? [];
        self::assertIsArray($messages);

        /** @var list<array{type: string, message: string}> $messages */
        return $messages;
    }

    /**
     * @param App<ContainerInterface> $app
     * @param array<string, string> $arguments
     */
    protected function urlFor(App $app, string $routeName, Event $event, array $arguments = []): string
    {
        return $app->getRouteCollector()->getRouteParser()->urlFor(
            $routeName,
            ['eventSlug' => $event->slug] + $arguments,
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function createParticipantWithStatus(
        App $app,
        string $role,
        Event $event,
        UserStatus $status,
    ): Participant {
        $participant = $this->createParticipantWithRole($app->getContainer(), $role, $event);
        $user = $participant->getUserButNotNull();
        $user->status = $status;
        $this->getService($app, UserRepository::class)->persist($user);

        return $participant;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    protected function assertRedirectedToLanding(App $app, Event $event, ResponseInterface $response): void
    {
        self::assertSame(302, $response->getStatusCode());
        self::assertSame($this->urlFor($app, 'landing', $event), $response->getHeaderLine('Location'));
    }

    /**
     * @param App<ContainerInterface> $app
     * @param array<string, string> $params
     */
    protected function translate(App $app, string $key, array $params = []): string
    {
        return $this->getService($app, TranslatorInterface::class)->trans($key, $params);
    }

    /**
     * PHP hands over an empty body when the request is larger than post_max_size.
     */
    protected function createOversizedRequest(string $path): ServerRequestInterface
    {
        $postMaxSize = ini_parse_quantity((string)ini_get('post_max_size'));
        self::assertGreaterThan(0, $postMaxSize, 'post_max_size is unlimited');

        return $this->createRequest($path, 'POST')->withHeader('Content-Length', (string)($postMaxSize + 1));
    }

    protected function postMaxSizeInMegabytes(): string
    {
        $postMaxSize = ini_parse_quantity((string)ini_get('post_max_size'));

        return max(1, intdiv($postMaxSize, 1_048_576)) . ' MB';
    }

    /**
     * @param App<ContainerInterface> $app
     * @param array<string, string> $params
     */
    protected function assertRefusedTo(
        App $app,
        FollowedRequest $followed,
        Event $event,
        string $routeName,
        string $type,
        string $translationKey,
        array $params = [],
    ): void {
        $trace = implode(' -> ', $followed->paths);
        self::assertSame(200, $followed->response->getStatusCode(), $trace);
        self::assertSame($this->urlFor($app, $routeName, $event), $followed->finalPath(), $trace);
        self::assertContains(
            ['type' => $type, 'message' => $this->translate($app, $translationKey, $params)],
            $followed->shownMessages,
            $trace,
        );
        self::assertSame([], $_SESSION['flashMessages'] ?? []);
    }

    /**
     * @param App<ContainerInterface> $app
     * @return list<string>
     */
    protected function flashed(App $app): array
    {
        return array_column(
            $this->getService($app, FlashMessagesBySession::class)->dumpMessagesIntoArray(),
            'message',
        );
    }

    protected function assertRefusedWith(string $code, callable $action): void
    {
        try {
            $action();
        } catch (RefusalException $exception) {
            self::assertSame($code, $exception->refusal->reason->code());

            return;
        }

        self::fail('The action was not refused with ' . $code);
    }

    /**
     * @param array<string, string> $attributes
     */
    protected function expectOneCount(string $name, array $attributes = []): Metrics
    {
        $metrics = $this->createMock(Metrics::class);
        $metrics->expects(self::once())
            ->method('count')
            ->willReturnCallback(
                static function (MetricName $metricName, int $value, array $actualAttributes) use (
                    $name,
                    $attributes,
                ): void {
                    self::assertSame($name, $metricName->value);
                    self::assertSame(1, $value);
                    self::assertSame($attributes, $actualAttributes);
                },
            );

        return $metrics;
    }
}
