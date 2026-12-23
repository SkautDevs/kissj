<?php

declare(strict_types=1);

namespace Tests\Functional;

use ArrayObject;
use Closure;
use kissj\Application\DateTimeUtils;
use kissj\Device\DeviceLoginService;
use kissj\Device\DeviceLoginToken;
use kissj\Device\DeviceLoginTokenRepository;
use kissj\Device\DevicePairingPollResult;
use kissj\Device\DevicePairingPollStatus;
use kissj\Device\DevicePairingService;
use kissj\Device\DeviceSessionRepository;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use kissj\Telemetry\Metrics;
use kissj\User\UserRepository;
use kissj\User\UserStatus;
use LeanMapper\Connection;
use LeanMapper\IEntityFactory;
use LeanMapper\IMapper;
use LogicException;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Slim\App;
use Tests\AppTestCase;

class DeviceLoginServiceTest extends AppTestCase
{
    private const string EVENT_SLUG = 'test-event-slug';
    private const string API_KEY = 'device-login-test-key';

    public function testCreateReturnsA64HexTokenAndStoresOnlyItsHash(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app);

        $loginToken = $this->service($app)->create($participant);

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $loginToken);
        $row = $this->getService($app, Connection::class)->fetch('SELECT * FROM device_login_token');
        self::assertNotNull($row);
        self::assertSame(hash('sha256', $loginToken), $row['token_hash']);
        self::assertSame($participant->id, $row['participant_id']);
        self::assertNull($row['used_at']);
        self::assertStringNotContainsString($loginToken, json_encode($row->toArray(), JSON_THROW_ON_ERROR));
    }

    public function testATokenLivesFiveMinutes(): void
    {
        $app = $this->getTestApp();
        $before = DateTimeUtils::getDateTime('+5 minutes')->getTimestamp();

        $loginToken = $this->service($app)->create($this->createLoginParticipant($app));

        $expiresAt = $this->findToken($app, $loginToken)->expiresAt->getTimestamp();
        self::assertGreaterThanOrEqual($before, $expiresAt);
        self::assertLessThanOrEqual(DateTimeUtils::getDateTime('+5 minutes')->getTimestamp(), $expiresAt);
    }

    public function testMintDeletesTheParticipantsUnusedTokens(): void
    {
        $app = $this->getTestApp();
        $service = $this->service($app);
        $participant = $this->createLoginParticipant($app);
        $other = $this->createLoginParticipant($app);
        $usedToken = $service->create($participant);
        $service->exchange($usedToken, $this->event($app));
        $firstToken = $service->create($participant);
        $othersToken = $service->create($other);

        $secondToken = $service->create($participant);

        self::assertExpired($service->exchange($firstToken, $this->event($app)));
        self::assertNotNull($this->findToken($app, $usedToken)->usedAt);
        self::assertApproved($service->exchange($secondToken, $this->event($app)));
        self::assertApproved($service->exchange($othersToken, $this->event($app)));
    }

    public function testMintingPurgesOnlyTokensExpiredMoreThanADayAgo(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app);
        $other = $this->createLoginParticipant($app);
        $oldUsed = $this->persistToken($app, $other, '-25 hours', '-25 hours');
        $oldUnused = $this->persistToken($app, $other, '-25 hours');
        $expiredToday = $this->persistToken($app, $other, '-23 hours');
        $valid = $this->persistToken($app, $other, '+4 minutes');

        $this->service($app)->create($participant);

        $repository = $this->getService($app, DeviceLoginTokenRepository::class);
        self::assertNull($repository->findByTokenHash($oldUsed));
        self::assertNull($repository->findByTokenHash($oldUnused));
        self::assertNotNull($repository->findByTokenHash($expiredToday));
        self::assertNotNull($repository->findByTokenHash($valid));
        self::assertSame(1, $repository->countBy(['participant' => $participant]));
        self::assertSame(3, $repository->countBy([]));
    }

    public function testCreateLocksTheParticipantRow(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app);
        $queries = $this->attachQueryCounter($app);

        $this->service($app)->create($participant);

        self::assertSame(['participant ' . $participant->id], $this->findRowLocks($queries));
    }

    public function testMintPurgesExpiredTokensBeforeItDeletesTheParticipantsOwn(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app);
        $queries = $this->attachQueryCounter($app);

        $this->service($app)->create($participant);

        $deletes = array_values(array_filter(
            $queries->getArrayCopy(),
            static fn (string $query): bool => preg_match('/^DELETE\s+FROM \W?device_login_token\b/', $query) === 1,
        ));
        self::assertCount(2, $deletes);
        self::assertStringContainsString('expires_at <', $deletes[0]);
        self::assertStringContainsString('used_at IS NULL', $deletes[1]);
    }

    public function testCreateRefusesAParticipantWithoutDeviceAccess(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app);
        $this->cancel($app, $participant);

        try {
            $this->service($app)->create($participant);
            self::fail('A cancelled participant got a login token');
        } catch (LogicException $exception) {
            self::assertSame('Login token requested without device access', $exception->getMessage());
        }

        self::assertSame(0, $this->getService($app, DeviceLoginTokenRepository::class)->countBy([]));
    }

    public function testExchangeGivesASessionOfTheTokensParticipant(): void
    {
        $app = $this->getTestApp();
        $service = $this->service($app);
        $this->createLoginParticipant($app);
        $participant = $this->createLoginParticipant($app);

        $result = $service->exchange($service->create($participant), $this->event($app));

        self::assertApproved($result);
        self::assertNotNull($result->sessionToken);
        self::assertNotNull($result->sessionExpiresAt);
        self::assertGreaterThan(DateTimeUtils::getDateTime('+5 months'), $result->sessionExpiresAt);
        $response = $app->handle(
            $this->createApiRequest('/v3/programme/participant/session', self::API_KEY)
                ->withHeader('X-Kissj-Device-Session', $result->sessionToken),
        );
        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeJson($response);
        self::assertIsArray($body['participant']);
        self::assertSame($participant->id, $body['participant']['id']);
    }

    public function testATokenWorksOnce(): void
    {
        $app = $this->getTestApp();
        $service = $this->service($app);
        $participant = $this->createLoginParticipant($app);
        $loginToken = $service->create($participant);

        self::assertApproved($service->exchange($loginToken, $this->event($app)));
        self::assertExpired($service->exchange($loginToken, $this->event($app)));

        self::assertSame(1, $this->countSessions($app, $participant));
    }

    public function testATokenOlderThanFiveMinutesIsExpired(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app);
        $loginToken = $this->service($app)->create($participant);
        $token = $this->findToken($app, $loginToken);
        $token->expiresAt = DateTimeUtils::getDateTime('-1 second');
        $this->getService($app, DeviceLoginTokenRepository::class)->persist($token);

        self::assertExpired($this->service($app)->exchange($loginToken, $this->event($app)));
        self::assertSame(0, $this->countSessions($app, $participant));
    }

    public function testATokenOfAnotherEventIsExpired(): void
    {
        $app = $this->getTestApp();
        $service = $this->service($app);
        $participant = $this->createLoginParticipant($app);
        $loginToken = $service->create($participant);
        $otherEvent = $this->getTestSlugEvent($this->getService($app, EventRepository::class));

        self::assertExpired($service->exchange($loginToken, $otherEvent));

        self::assertSame(0, $this->countSessions($app, $participant));
        self::assertNull($this->findToken($app, $loginToken)->usedAt);
    }

    public function testATokenOfACancelledParticipantIsExpired(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app);
        $loginToken = $this->service($app)->create($participant);
        $this->cancel($app, $participant);

        self::assertExpired($this->service($app)->exchange($loginToken, $this->event($app)));
        self::assertSame(0, $this->countSessions($app, $participant));
    }

    public function testAnUnknownTokenIsExpired(): void
    {
        $app = $this->getTestApp();
        $this->createLoginParticipant($app);

        self::assertExpired($this->service($app)->exchange(str_repeat('0', 64), $this->event($app)));
    }

    public function testExchangeLocksTheTokenRow(): void
    {
        $app = $this->getTestApp();
        $loginToken = $this->service($app)->create($this->createLoginParticipant($app));
        $tokenId = $this->findToken($app, $loginToken)->id;
        $queries = $this->attachQueryCounter($app);

        $this->service($app)->exchange($loginToken, $this->event($app));

        self::assertSame(['device_login_token ' . $tokenId], $this->findRowLocks($queries));
    }

    public function testATokenUsedWhileTheExchangeWaitedForTheLockIsExpired(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app);
        $loginToken = $this->service($app)->create($participant);
        $service = $this->buildService($app, repository: $this->repositoryWithHookBeforeLock(
            $app,
            fn () => $this->getService($app, Connection::class)->query(
                'UPDATE device_login_token SET used_at = %s',
                DateTimeUtils::formatAtom(DateTimeUtils::getDateTime()),
            ),
        ));

        self::assertExpired($service->exchange($loginToken, $this->event($app)));
        self::assertSame(0, $this->countSessions($app, $participant));
    }

    public function testTheTokenIsNeverLogged(): void
    {
        $app = $this->getTestApp();
        $service = $this->service($app);
        $loginToken = $service->create($this->createLoginParticipant($app));

        $approved = $service->exchange($loginToken, $this->event($app));
        $service->exchange($loginToken, $this->event($app));

        self::assertCount(1, $this->getLoggedContexts('Device login token created'));
        self::assertCount(1, $this->getLoggedContexts('Device login token exchanged'));
        self::assertNotNull($approved->sessionToken);
        foreach ($this->getTestLogHandler()->getRecords() as $record) {
            $logged = $record->message . json_encode([$record->context, $record->extra], JSON_THROW_ON_ERROR);
            self::assertStringNotContainsString($loginToken, $logged);
            self::assertStringNotContainsString(hash('sha256', $loginToken), $logged);
            self::assertStringNotContainsString($approved->sessionToken, $logged);
        }
    }

    public function testItCountsCreatedAndExchangedTokens(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app);
        $attributes = ['event' => self::EVENT_SLUG];

        $loginToken = $this->buildService($app, $this->expectOneCount('login_tokens.created', $attributes))
            ->create($participant);
        $service = $this->buildService($app, $this->expectOneCount('login_tokens.exchanged', $attributes));

        self::assertApproved($service->exchange($loginToken, $this->event($app)));
        self::assertExpired($service->exchange($loginToken, $this->event($app)));
    }

    public function testTheLoginAddressNamesTheParticipant(): void
    {
        $this->setEnv('EVENT_APP_URL', 'https://app.example');
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app);

        self::assertSame(
            'https://app.example/' . self::EVENT_SLUG . '/prihlaseni?kod=abc&ucastnik=' . $participant->id,
            $this->service($app)->loginUrl($this->event($app), $participant, 'abc'),
        );
    }

    public function testThereIsNoLoginAddressWithoutAnAppAddress(): void
    {
        $this->setEnv('EVENT_APP_URL', '');
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app);

        self::assertNull($this->service($app)->loginUrl($this->event($app), $participant, 'abc'));
    }

    private static function assertApproved(DevicePairingPollResult $result): void
    {
        self::assertSame(DevicePairingPollStatus::Approved, $result->status);
    }

    private static function assertExpired(DevicePairingPollResult $result): void
    {
        self::assertEquals(DevicePairingPollResult::withoutSession(DevicePairingPollStatus::Expired), $result);
    }

    /**
     * @param ArrayObject<int, string> $queries
     * @return list<string>
     */
    private function findRowLocks(ArrayObject $queries): array
    {
        // the two shapes only Repository::lockRow() and Repository::findWithLock() write
        $lockPattern = '/^SELECT (?:id|\*) FROM \W?(participant|device_login_token)\W? WHERE id = (\d+)/';
        $locks = [];
        foreach ($queries as $query) {
            if (preg_match($lockPattern, $query, $lock) === 1) {
                $locks[] = $lock[1] . ' ' . $lock[2];
            }
        }

        return $locks;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function service(App $app): DeviceLoginService
    {
        return $this->getService($app, DeviceLoginService::class);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function event(App $app): Event
    {
        return $this->getService($app, EventRepository::class)->getOneBy(['slug' => self::EVENT_SLUG]);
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
    private function cancel(App $app, Participant $participant): void
    {
        $user = $participant->getUserButNotNull();
        $user->status = UserStatus::Cancelled;
        $this->getService($app, UserRepository::class)->persist($user);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function persistToken(
        App $app,
        Participant $participant,
        string $expiresAt,
        ?string $usedAt = null,
    ): string {
        $token = new DeviceLoginToken();
        $token->participant = $participant;
        $token->tokenHash = DeviceLoginToken::hashToken(bin2hex(random_bytes(32)));
        $token->expiresAt = DateTimeUtils::getDateTime($expiresAt);
        $token->usedAt = $usedAt === null ? null : DateTimeUtils::getDateTime($usedAt);
        $this->getService($app, DeviceLoginTokenRepository::class)->persist($token);

        return $token->tokenHash;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function findToken(App $app, string $loginToken): DeviceLoginToken
    {
        return $this->getService($app, DeviceLoginTokenRepository::class)
            ->getOneBy(['token_hash' => hash('sha256', $loginToken)]);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function countSessions(App $app, Participant $participant): int
    {
        return $this->getService($app, DeviceSessionRepository::class)->countBy(['participant' => $participant]);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function buildService(
        App $app,
        ?Metrics $metrics = null,
        ?DeviceLoginTokenRepository $repository = null,
    ): DeviceLoginService {
        return new DeviceLoginService(
            $repository ?? $this->getService($app, DeviceLoginTokenRepository::class),
            $this->getService($app, ParticipantRepository::class),
            $this->getService($app, DevicePairingService::class),
            $this->getService($app, LoggerInterface::class),
            $metrics ?? $this->getService($app, Metrics::class),
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function repositoryWithHookBeforeLock(App $app, Closure $hook): DeviceLoginTokenRepository
    {
        return new class (
            $this->getService($app, Connection::class),
            $this->getService($app, IMapper::class),
            $this->getService($app, IEntityFactory::class),
            $hook,
        ) extends DeviceLoginTokenRepository {
            public function __construct(
                Connection $connection,
                IMapper $mapper,
                IEntityFactory $entityFactory,
                private readonly Closure $hook,
            ) {
                parent::__construct($connection, $mapper, $entityFactory);
            }

            protected function getTable(): string
            {
                return 'device_login_token';
            }

            public function findWithLock(int $id): ?DeviceLoginToken
            {
                ($this->hook)();
                $token = parent::findWithLock($id);
                assert($token === null || $token instanceof DeviceLoginToken);

                return $token;
            }
        };
    }
}
