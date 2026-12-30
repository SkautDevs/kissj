<?php

declare(strict_types=1);

namespace kissj\Settings;

use Aws\Handler\Guzzle\GuzzleHandler;
use Aws\S3\S3Client;
use Dotenv\Dotenv;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use kissj\ApiClient\ApiClientAuthenticator;
use kissj\ApiClient\ApiClientRepository;
use kissj\Application\DateTimeUtils;
use kissj\Application\HealthController;
use kissj\Authorization\AdminRouteAccessResolver;
use kissj\BankPayment\BankPaymentRepository;
use kissj\BankPayment\FioBankPaymentService;
use kissj\BankPayment\FioBankReaderFactory;
use kissj\BankPayment\TatraBankPaymentService;
use kissj\Deal\DealService;
use kissj\Device\DeviceApiController;
use kissj\Device\DeviceLoginService;
use kissj\Device\DeviceLoginTokenRepository;
use kissj\Device\DevicePairingAttemptRepository;
use kissj\Device\DevicePairingController;
use kissj\Device\DevicePairingRepository;
use kissj\Device\DevicePairingService;
use kissj\Device\DeviceSessionRepository;
use kissj\Entry\EntryController;
use kissj\Event\ContentArbiterGuest;
use kissj\Event\ContentArbiterIst;
use kissj\Event\ContentArbiterPatrolLeader;
use kissj\Event\ContentArbiterPatrolParticipant;
use kissj\Event\ContentArbiterTechnicalTeamLeader;
use kissj\Event\ContentArbiterTechnicalTeamParticipant;
use kissj\Event\ContentArbiterTroopLeader;
use kissj\Event\ContentArbiterTroopParticipant;
use kissj\Event\EventController;
use kissj\Event\EventRepository;
use kissj\Event\EventScope;
use kissj\Event\EventService;
use kissj\Export\ExportController;
use kissj\Export\ExportService;
use kissj\FileHandler\SaveFileHandler;
use kissj\FileHandler\LocalSaveFileHandler;
use kissj\FileHandler\S3BucketSaveFileHandler;
use kissj\FlashMessages\FlashMessagesBySession;
use kissj\Telemetry\Sentry\Collector;
use kissj\Mailer\FailedEmails;
use kissj\Mailer\MailerSettings;
use kissj\Mailer\Mailer;
use kissj\Middleware\AddCorsHeaderForAppDomainsMiddleware;
use kissj\Middleware\AdminsOnlyMiddleware;
use kissj\Middleware\ApiClientMiddleware;
use kissj\Middleware\ApiRefusalMiddleware;
use kissj\Middleware\CheckLeaderParticipants;
use kissj\Middleware\ChoosedRoleOnlyMiddleware;
use kissj\Middleware\ContentSecurityPolicy;
use kissj\Middleware\ContentSecurityPolicyMiddleware;
use kissj\Middleware\CrossSiteRequestMiddleware;
use kissj\Middleware\DevicePairingAllowedOnlyMiddleware;
use kissj\Middleware\DeviceSessionMiddleware;
use kissj\Middleware\EventInfoMiddleware;
use kissj\Middleware\FailedEmailWarningMiddleware;
use kissj\Middleware\LocalizationResolverMiddleware;
use kissj\Middleware\LockedStatusOnlyMiddleware;
use kissj\Middleware\LoggedOnlyMiddleware;
use kissj\Middleware\MonologContextMiddleware;
use kissj\Middleware\NonLoggedOnlyMiddleware;
use kissj\Middleware\OpenStatusOnlyMiddleware;
use kissj\Middleware\OwnerTicketTransferAllowedOnlyMiddleware;
use kissj\Middleware\PaidCancelledStatusOnlyMiddleware;
use kissj\Middleware\PaidProgrammesAllowedOnlyMiddleware;
use kissj\Middleware\PaidStatusOnlyMiddleware;
use kissj\Middleware\PatrolLeadersOnlyMiddleware;
use kissj\Middleware\PhoneDetectionMiddleware;
use kissj\Middleware\PhoneDetector;
use kissj\Middleware\ProgrammeAdminsOnlyMiddleware;
use kissj\Middleware\RequestTooLargeMiddleware;
use kissj\Middleware\RoleChoosableOnlyMiddleware;
use kissj\Middleware\SubcampAssignmentAllowedOnlyMiddleware;
use kissj\Middleware\TechnicalTeamLeadersOnlyMiddleware;
use kissj\Telemetry\Sentry\ContextMiddleware;
use kissj\Telemetry\Sentry\HttpContextMiddleware;
use kissj\Telemetry\Sentry\SecurityReportUri;
use kissj\Telemetry\Sentry\TransactionMiddleware;
use kissj\Middleware\TroopLeadersOnlyMiddleware;
use kissj\Middleware\TroopParticipantsOnlyMiddleware;
use kissj\Middleware\UserAuthenticationMiddleware;
use kissj\Middleware\WebRefusalMiddleware;
use kissj\Order\OrderAdminController;
use kissj\Order\OrderService;
use kissj\Order\ParticipantOrderLineRepository;
use kissj\Order\ParticipantOrderRepository;
use kissj\Orm\Mapper;
use kissj\Participant\Admin\AdminEventController;
use kissj\Participant\Admin\AdminJsonController;
use kissj\Participant\Admin\AdminParticipantController;
use kissj\Participant\Admin\AdminPaymentController;
use kissj\Participant\Admin\AdminService;
use kissj\Participant\Admin\AdminTroopController;
use kissj\Participant\Admin\PaymentTransferService;
use kissj\Participant\Admin\SubcampAssignmentService;
use kissj\Participant\CancellationPolicy;
use kissj\Participant\EntryCodeVisibility;
use kissj\Participant\Guest\GuestRepository;
use kissj\Participant\Ist\IstRepository;
use kissj\Participant\ParticipantApiController;
use kissj\Participant\ParticipantController;
use kissj\Participant\ParticipantFileService;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantService;
use kissj\Participant\ParticipantStatisticsService;
use kissj\Participant\Patrol\PatrolController;
use kissj\Participant\Patrol\PatrolLeaderRepository;
use kissj\Participant\Patrol\PatrolParticipantRepository;
use kissj\Participant\Patrol\PatrolService;
use kissj\Participant\TechnicalTeam\TechnicalTeamController;
use kissj\Participant\TechnicalTeam\TechnicalTeamService;
use kissj\Participant\TechnicalTeam\TechnicalTeamLeaderRepository;
use kissj\Participant\TechnicalTeam\TechnicalTeamParticipantRepository;
use kissj\Participant\TieCodeVisibility;
use kissj\Participant\Troop\TroopController;
use kissj\Participant\Troop\TroopLeaderRepository;
use kissj\Participant\Troop\TroopParticipantRepository;
use kissj\Participant\Troop\TroopService;
use kissj\Participant\TshirtService;
use kissj\ParticipantVendor\ParticipantVendorController;
use kissj\Payment\FinancesStatisticsService;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentService;
use kissj\Payment\QrCodeService;
use kissj\PdfGenerator\MPdfGenerator;
use kissj\PdfGenerator\PdfGenerator;
use kissj\Programme\Image\ProgrammeImageAdminController;
use kissj\Programme\Image\ProgrammeImageController;
use kissj\Programme\Image\ProgrammeImageProcessor;
use kissj\Programme\Image\ProgrammeImageRepository;
use kissj\Programme\Image\ProgrammeImageService;
use kissj\Programme\Import\ProgrammeImportService;
use kissj\Programme\Place\ProgrammePlaceAdminController;
use kissj\Programme\Place\ProgrammePlaceRepository;
use kissj\Programme\Place\ProgrammePlaceService;
use kissj\Programme\ProgrammeAdminController;
use kissj\Programme\ProgrammeApiController;
use kissj\Programme\ProgrammeEnrolmentRepository;
use kissj\Programme\ProgrammeEnrolmentService;
use kissj\Programme\ProgrammeOrderService;
use kissj\Programme\ProgrammePricing;
use kissj\Programme\ProgrammeRepository;
use kissj\Programme\ProgrammeSectionAdminController;
use kissj\Programme\ProgrammeSectionRepository;
use kissj\Programme\ProgrammeService;
use kissj\Session\RedisSessionHandler;
use kissj\Skautis\SkautisController;
use kissj\Skautis\SkautisFactory;
use kissj\Skautis\SkautisService;
use kissj\Telemetry\Sentry\DibiSpanListener;
use kissj\Telemetry\Sentry\SkautisSpanListener;
use kissj\Telemetry\Sentry\UrlRedactor;
use kissj\Telemetry\Metrics;
use kissj\Translation\CurrentTranslator;
use kissj\Translation\TranslatorFactory;
use kissj\User\UserRegeneration;
use LeanMapper\Connection;
use LeanMapper\DefaultEntityFactory;
use LeanMapper\IEntityFactory;
use LeanMapper\IMapper;
use LogicException;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use Monolog\Processor\GitProcessor;
use Monolog\Processor\UidProcessor;
use Monolog\Processor\WebProcessor;
use Mpdf\Config\ConfigVariables;
use Mpdf\Config\FontVariables;
use Mpdf\Mpdf;
use Negotiation\LanguageNegotiator;
use Psr\Container\ContainerInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Log\LoggerInterface;
use Redis;
use Sentry\Client as SentryClient;
use Sentry\ClientBuilder;
use Sentry\Event as SentryEvent;
use Sentry\Logs\Logs as SentryLogs;
use Sentry\Monolog\ExceptionToSentryIssueHandler;
use Sentry\Monolog\LogToSentryIssueHandler;
use Sentry\Monolog\LogsHandler as SentryLogsHandler;
use Sentry\SentrySdk;
use Sentry\State\Hub as SentryHub;
use Sentry\Tracing\GuzzleTracingMiddleware;
use SessionHandlerInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Views\Twig;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Bridge\Twig\Mime\BodyRenderer;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\EventListener\MessageListener;
use Symfony\Component\Mailer\Mailer as SymfonyMailer;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Extension\DebugExtension;
use Twig\TwigFilter;
use Twig\TwigFunction;

use function DI\autowire;
use function DI\get;

class Settings
{
    /** @var string[] */
    private const array LOCALES_AVAILABLE = ['en', 'cs', 'sk'];

    /**
     * @return array<string, mixed>
     */
    public function getContainerDefinition(string $envPath, string $envFilename, string $tempPath): array
    {
        $dotenv = Dotenv::createImmutable($envPath, $envFilename);
        if (!isset($_ENV['DEBUG']) || $_ENV['DEBUG'] === 'true') {
            // expensive call, do not want to call this in production
            $dotenv->safeLoad();
        }
        $this->validateAllSettings($dotenv);

        // computed here (not in the Connection closure) because compiled DI cannot capture closure vars;
        // default only - must match the phinx target in tests/phinxConfiguration.php
        $_ENV['DATABASE_PATH'] ??= $tempPath . '/db_tests.sqlite';

        $env = EnvSettings::fromArray($_ENV, $envFilename);

        $beforeSend = function (SentryEvent $event): SentryEvent {
            return UrlRedactor::scrub($event);
        };

        // init every time for capturing performance
        $sentryClient = ClientBuilder::create([
            'dsn' => $env->sentryDsn,
            'environment' => $env->debug ? 'DEBUG' : 'PROD',
            'traces_sample_rate' => $env->sentryTracesSampleRate,
            'profiles_sample_rate' => $env->sentryProfilesSampleRate,
            'release' => 'kissj@' . $env->gitHash,
            'log_flush_threshold' => 100,
            'before_send' => $beforeSend,
            // transactions dispatch to their own callback and ship request data on every sampled request
            'before_send_transaction' => $beforeSend,
            'before_send_log' => UrlRedactor::scrubLog(...),
            'trace_propagation_targets' => [],
        ])->getClient();
        SentrySdk::init()->bindClient($sentryClient);

        $sentryHub = new SentryHub($sentryClient);
        SentrySdk::setCurrentHub($sentryHub);
        register_shutdown_function(static function (): void {
            (new Metrics())->flush();
            SentryLogs::getInstance()->flush();
        });

        // autowired classes are not compiled automatically, hence here we about to tell them to DI
        // https://php-di.org/doc/performances.html#optimizing-for-compilation
        $container = [
            AdminEventController::class => autowire(),
            AdminJsonController::class => autowire(),
            AdminParticipantController::class => autowire(),
            AdminPaymentController::class => autowire(),
            AdminRouteAccessResolver::class => autowire(),
            AdminService::class => autowire(),
            AdminsOnlyMiddleware::class => autowire(),
            AdminTroopController::class => autowire(),
            ApiClientAuthenticator::class => autowire(),
            ApiClientMiddleware::class => autowire(),
            ApiClientRepository::class => autowire(),
            ApiRefusalMiddleware::class => autowire(),
            BankPaymentRepository::class => autowire(),
            CancellationPolicy::class => autowire(),
            CheckLeaderParticipants::class => autowire(),
            ChoosedRoleOnlyMiddleware::class => autowire(),
            ContentArbiterGuest::class => autowire(),
            ContentArbiterIst::class => autowire(),
            ContentArbiterPatrolLeader::class => autowire(),
            ContentArbiterPatrolParticipant::class => autowire(),
            ContentArbiterTechnicalTeamLeader::class => autowire(),
            ContentArbiterTechnicalTeamParticipant::class => autowire(),
            ContentArbiterTroopLeader::class => autowire(),
            ContentArbiterTroopParticipant::class => autowire(),
            ContentSecurityPolicy::class => autowire(),
            ContentSecurityPolicyMiddleware::class => autowire(),
            ContextMiddleware::class => autowire(),
            CrossSiteRequestMiddleware::class => autowire(),
            DealService::class => autowire(),
            DeviceApiController::class => autowire(),
            DeviceLoginService::class => autowire(),
            DeviceLoginTokenRepository::class => autowire(),
            DevicePairingAllowedOnlyMiddleware::class => autowire(),
            DevicePairingAttemptRepository::class => autowire(),
            DevicePairingController::class => autowire(),
            DevicePairingRepository::class => autowire(),
            DevicePairingService::class => autowire(),
            DeviceSessionMiddleware::class => autowire(),
            DeviceSessionRepository::class => autowire(),
            EntryCodeVisibility::class => autowire(),
            EntryController::class => autowire(),
            EventController::class => autowire(),
            EventInfoMiddleware::class => autowire(),
            EventRepository::class => autowire(),
            EventScope::class => autowire(),
            EventService::class => autowire(),
            ExportController::class => autowire(),
            ExportService::class => autowire(),
            FailedEmails::class => autowire(),
            FailedEmailWarningMiddleware::class => autowire(),
            FinancesStatisticsService::class => autowire(),
            FioBankPaymentService::class => autowire(),
            FioBankReaderFactory::class => autowire(),
            GuestRepository::class => autowire(),
            HealthController::class => autowire(),
            HttpContextMiddleware::class => autowire(),
            IstRepository::class => autowire(),
            LanguageNegotiator::class => autowire(),
            LocalizationResolverMiddleware::class => autowire(),
            LockedStatusOnlyMiddleware::class => autowire(),
            LoggedOnlyMiddleware::class => autowire(),
            Mailer::class => autowire(),
            Metrics::class => autowire(),
            MonologContextMiddleware::class => autowire(),
            NonLoggedOnlyMiddleware::class => autowire(),
            OpenStatusOnlyMiddleware::class => autowire(),
            OrderAdminController::class => autowire(),
            OrderService::class => autowire(),
            OwnerTicketTransferAllowedOnlyMiddleware::class => autowire(),
            PaidCancelledStatusOnlyMiddleware::class => autowire(),
            PaidProgrammesAllowedOnlyMiddleware::class => autowire(),
            PaidStatusOnlyMiddleware::class => autowire(),
            ParticipantApiController::class => autowire(),
            ParticipantController::class => autowire(),
            ParticipantFileService::class => autowire(),
            ParticipantOrderLineRepository::class => autowire(),
            ParticipantOrderRepository::class => autowire(),
            ParticipantRepository::class => autowire(),
            ParticipantService::class => autowire(),
            ParticipantStatisticsService::class => autowire(),
            ParticipantVendorController::class => autowire(),
            PatrolController::class => autowire(),
            PatrolLeaderRepository::class => autowire(),
            PatrolLeadersOnlyMiddleware::class => autowire(),
            PatrolParticipantRepository::class => autowire(),
            PatrolService::class => autowire(),
            PaymentRepository::class => autowire(),
            PaymentService::class => autowire(),
            PaymentTransferService::class => autowire(),
            PhoneDetectionMiddleware::class => autowire(),
            PhoneDetector::class => autowire(),
            ProgrammeAdminController::class => autowire(),
            ProgrammeAdminsOnlyMiddleware::class => autowire(),
            ProgrammeApiController::class => autowire(),
            ProgrammeImageAdminController::class => autowire(),
            ProgrammeImageController::class => autowire(),
            ProgrammeImageProcessor::class => autowire(),
            ProgrammeImageRepository::class => autowire(),
            ProgrammeImageService::class => autowire(),
            ProgrammeImportService::class => autowire(),
            ProgrammePlaceAdminController::class => autowire(),
            ProgrammePlaceRepository::class => autowire(),
            ProgrammePlaceService::class => autowire(),
            ProgrammeEnrolmentRepository::class => autowire(),
            ProgrammeEnrolmentService::class => autowire(),
            ProgrammeOrderService::class => autowire(),
            ProgrammePricing::class => autowire(),
            ProgrammeRepository::class => autowire(),
            ProgrammeSectionAdminController::class => autowire(),
            ProgrammeSectionRepository::class => autowire(),
            ProgrammeService::class => autowire(),
            QrCodeService::class => autowire(),
            RequestTooLargeMiddleware::class => autowire(),
            RoleChoosableOnlyMiddleware::class => autowire(),
            SkautisController::class => autowire(),
            SkautisService::class => autowire(),
            SubcampAssignmentAllowedOnlyMiddleware::class => autowire(),
            SubcampAssignmentService::class => autowire(),
            TatraBankPaymentService::class => autowire(),
            TechnicalTeamController::class => autowire(),
            TechnicalTeamLeaderRepository::class => autowire(),
            TechnicalTeamLeadersOnlyMiddleware::class => autowire(),
            TechnicalTeamParticipantRepository::class => autowire(),
            TechnicalTeamService::class => autowire(),
            TieCodeVisibility::class => autowire(),
            TransactionMiddleware::class => autowire(),
            TroopController::class => autowire(),
            TroopLeaderRepository::class => autowire(),
            TroopLeadersOnlyMiddleware::class => autowire(),
            TroopParticipantRepository::class => autowire(),
            TroopParticipantsOnlyMiddleware::class => autowire(),
            TroopService::class => autowire(),
            TshirtService::class => autowire(),
            UserAuthenticationMiddleware::class => autowire(),
            WebRefusalMiddleware::class => autowire(),
        ];

        $container[Connection::class] = function (EnvSettings $env) {
            $connection = match ($env->dbType) {
                'sqlite' => new Connection([
                    'driver' => 'sqlite',
                    'database' => $env->databasePath,
                    'formatDateTime' => 'Y-m-d H:i:s', // match the ISO format phinx writes so datetimes round-trip
                    'formatDate' => 'Y-m-d',
                    'onConnect' => ['PRAGMA foreign_keys = ON'],// parity with postgres, which always enforces FKs
                ]),
                default => new Connection([
                    'driver' => 'postgre',
                    'host' => $env->databaseHost,
                    'username' => $env->postgresUser,
                    'password' => $env->postgresPassword,
                    'database' => $env->postgresDb,
                    'onConnect' => [sprintf("SET TIME ZONE '%s'", DateTimeUtils::TIMEZONE)],
                ]),
            };
            $connection->onEvent[] = new DibiSpanListener();

            return $connection;
        };
        $container[SaveFileHandler::class] = match ($env->fileHandlerType) {
            'local' => new LocalSaveFileHandler(),
            's3bucket' => get(S3BucketSaveFileHandler::class),
            default => throw new \UnexpectedValueException('Got unknown FileHandler type parameter: '
                . $env->fileHandlerType),
        };
        $container[IMapper::class] = autowire(Mapper::class);
        $container[IEntityFactory::class] = autowire(DefaultEntityFactory::class);
        $container[SentryClient::class] = $sentryClient;
        $container[SecurityReportUri::class] = fn (SentryClient $client) => new SecurityReportUri(
            $client->getOptions(),
        );
        $container[EnvSettings::class] = $env;
        $container[SentryHub::class] = $sentryHub;

        $container[Logger::class] = function (SentryHub $sentryHub, EnvSettings $env): LoggerInterface {
            $logger = new Logger('KISSJ');
            $logger->pushProcessor(new UidProcessor());
            $logger->pushProcessor(new GitProcessor());
            $logger->pushProcessor(new WebProcessor());
            $logger->pushHandler(
                new StreamHandler('php://stdout', $env->loggerLevel),
            );
            $logger->pushHandler(
                new ExceptionToSentryIssueHandler($sentryHub, Level::Warning),
            );
            $logger->pushHandler(
                new LogToSentryIssueHandler($sentryHub, Level::Warning),
            );
            $logger->pushHandler(
                new SentryLogsHandler(Level::Info),
            );

            if ($env->debug) {
                $logger->pushHandler(
                    new StreamHandler(__DIR__ . '/../../logs/debug.log', Level::Debug),
                );
            }

            return $logger;
        };
        $container[LoggerInterface::class] = get(Logger::class);
        $container[MailerSettings::class] = fn (EnvSettings $env) => new MailerSettings(
            $env->mailDsn,
        );
        $container[EventDispatcherInterface::class] = function (Twig $twig): EventDispatcherInterface {
            $dispatcher = new EventDispatcher();
            $dispatcher->addSubscriber(
                new MessageListener(renderer: new BodyRenderer($twig->getEnvironment())),
            );

            return $dispatcher;
        };
        $container[MailerInterface::class] = fn (
            MailerSettings $mailerSettings,
            EventDispatcherInterface $eventDispatcher,
            LoggerInterface $logger,
        ): MailerInterface => new SymfonyMailer(
            Transport::fromDsn($mailerSettings->mailDsn, $eventDispatcher, logger: $logger),
            dispatcher: $eventDispatcher,
        );
        $container[Mpdf::class] = function () {
            /** @var array{fontDir: list<string>} $configDefaults */
            $configDefaults = (new ConfigVariables())->getDefaults();
            /** @var array{fontdata: array<string, array<string, string>>} $fontDefaults */
            $fontDefaults = (new FontVariables())->getDefaults();

            $mpdf = new Mpdf([
                'tempDir' => __DIR__ . '/../../temp/mpdf',
                // badges can use only included ttf fonts
                'fontDir' => array_merge($configDefaults['fontDir'], [__DIR__ . '/../../public/fonts']),
                'fontdata' => $fontDefaults['fontdata'] + [
                    'themix' => ['R' => 'TheMixLT.ttf', 'B' => 'TheMixLT-Bold.ttf'],
                    'skautbold' => ['R' => 'SkautBold.ttf', 'B' => 'SkautBold.ttf'],
                    'seatren' => ['R' => 'seatren-truetype.ttf', 'B' => 'seatren-truetype.ttf'],
                    'luciaosans' => ['R' => 'luciaosans-truetype.ttf', 'B' => 'luciaosans-truetype.ttf'],
                ],
            ]);

            $publicDir = realpath(__DIR__ . '/../../public');
            if ($publicDir === false) {
                throw new LogicException('public directory is missing');
            }
            $mpdf->SetBasePath($publicDir);

            return $mpdf;
        };
        $container[SessionHandlerInterface::class] = new RedisSessionHandler(
            new Redis(),
            $env->redisHost,
            $env->redisPort,
            $env->redisPassword,
        );
        $container[S3BucketSaveFileHandler::class] = fn (
            S3Client $s3Client,
            Collector $sentryCollector,
            EnvSettings $env,
        ) => new S3BucketSaveFileHandler(
            $s3Client,
            $env->s3Bucket,
            $sentryCollector,
        );
        $container[Client::class] = function (): Client {
            $handlerStack = HandlerStack::create();
            $handlerStack->push(GuzzleTracingMiddleware::trace(), 'sentry_tracing');

            return new Client(['handler' => $handlerStack]);
        };
        $container[ClientInterface::class] = get(Client::class);
        $container[S3Client::class] = fn (EnvSettings $env, Client $httpClient) => new S3Client([
            'version' => 'latest',
            'region' => $env->s3Region,
            'endpoint' => $env->s3Endpoint,
            'use_path_style_endpoint' => true,
            'credentials' => [
                'key' => $env->s3Key,
                'secret' => $env->s3Secret,
            ],
            'http_handler' => new GuzzleHandler($httpClient),
        ]);
        $container[SkautisFactory::class] = fn (EnvSettings $env) => new SkautisFactory(
            $env->skautisUseTest,
            new SkautisSpanListener(),
        );
        $container[AddCorsHeaderForAppDomainsMiddleware::class] = function (EnvSettings $env) {
            return new AddCorsHeaderForAppDomainsMiddleware(
                $env->corsAllowedOrigins,
                new ResponseFactory(),
            );
        };
        $container[ResponseFactoryInterface::class] = get(ResponseFactory::class);
        $container[PdfGenerator::class] = get(MPdfGenerator::class);
        $container[TranslatorFactory::class] = function (EnvSettings $env) {
            return new TranslatorFactory(
                $env->defaultLocale,
                $env->templateCache ? __DIR__ . '/../../temp/translations' : null,
                $env->debug,
            );
        };
        $container[CurrentTranslator::class] = autowire(CurrentTranslator::class);
        $container[TranslatorInterface::class] = get(CurrentTranslator::class);
        $container[Twig::class] = function (
            UserRegeneration $userRegeneration,
            CurrentTranslator $translator,
            FlashMessagesBySession $flashMessages,
            EnvSettings $env,
            TieCodeVisibility $tieCodeVisibility,
            ContainerInterface $container,
        ) {
            $view = Twig::create(
                [
                    __DIR__ . '/../Templates/translatable',
                    __DIR__ . '/../../public',
                ],
                [
                    'cache' => $env->templateCache ? __DIR__ . '/../../temp/twig' : false,
                    'debug' => $env->debug,
                ],
            );

            $view->getEnvironment()->addGlobal('flashMessages', $flashMessages);

            $user = $userRegeneration->getCurrentUser();
            // Twig is a DI singleton; these globals are per-request state mutated on a
            // shared instance. Safe under PHP-FPM (fresh container per request), unsafe
            // under long-lived workers (FrankenPHP/RoadRunner): user/event/flashMessages/
            // locale will leak across requests. Worker-readiness fix: wrap each global in
            // a request-scoped resolver (proxy pattern, like CurrentTranslator) or move
            // registration into middleware that runs per request and resets on the way out.
            $view->getEnvironment()->addGlobal('user', $user);

            $view->getEnvironment()->addFunction(new TwigFunction(
                'canAccessRoute',
                static function (string $routeName) use ($user, $container): bool {
                    if ($user === null) {
                        return false;
                    }

                    $routeAccessResolver = $container->get(AdminRouteAccessResolver::class);
                    if ($routeAccessResolver instanceof AdminRouteAccessResolver === false) {
                        throw new LogicException('AdminRouteAccessResolver is not registered in the container');
                    }

                    return $routeAccessResolver->canAccessRoute($user, $routeName);
                },
            ));

            $view->addExtension(new DebugExtension()); // not needed to disable in production
            $view->addExtension(new TranslationExtension($translator));
            $view->addExtension(new TwigExtension($tieCodeVisibility));

            $view->getEnvironment()->addFilter(new TwigFilter('transGendered', $translator->transGendered(...)));

            return $view;
        };

        return $container;
    }

    private function validateAllSettings(Dotenv $dotenv): void
    {
        $dotenv->required('BASEPATH');
        $dotenv->required('DEBUG')->notEmpty()->isBoolean();
        $dotenv->required('TEMPLATE_CACHE')->notEmpty()->isBoolean();
        $dotenv->required('DEFAULT_LOCALE')->notEmpty()->allowedValues(self::LOCALES_AVAILABLE);
        $dotenv->required('LOGGER_LEVEL')->notEmpty()->allowedValues(Level::NAMES);
        $dotenv->required('MAIL_DSN');
        $dotenv->required('FILE_HANDLER_TYPE')->allowedValues([
            'local',
            's3bucket',
        ]); // cannot use const - container won't compile
        $dotenv->required('S3_BUCKET');
        $dotenv->required('S3_KEY');
        $dotenv->required('S3_SECRET');
        $dotenv->required('S3_REGION');
        $dotenv->required('S3_ENDPOINT');
        $dotenv->ifPresent('DB_TYPE')->allowedValues(['postgresql', 'sqlite']);
        $dotenv->required('DATABASE_HOST');
        $dotenv->required('POSTGRES_USER');
        $dotenv->required('POSTGRES_PASSWORD');
        $dotenv->required('POSTGRES_DB');
        $dotenv->required('SENTRY_DSN');
        $dotenv->required('SKAUTIS_USE_TEST')->isBoolean();
        $dotenv->required('GIT_HASH');
        $dotenv->required('REDIS_HOST')->notEmpty();
        $dotenv->required('REDIS_PORT')->notEmpty()->isInteger();
        $dotenv->required('REDIS_PASSWORD');
    }
}
