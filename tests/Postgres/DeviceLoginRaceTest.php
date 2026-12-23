<?php

declare(strict_types=1);

namespace Tests\Postgres;

use Closure;
use kissj\Application\DateTimeUtils;
use kissj\Device\DeviceLoginService;
use kissj\Device\DeviceLoginToken;
use kissj\Device\DeviceLoginTokenRepository;
use kissj\Device\DeviceSessionRepository;
use kissj\Event\EventRepository;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use Psr\Container\ContainerInterface;
use Slim\App;

class DeviceLoginRaceTest extends RaceTestCase
{
    private const string EVENT_SLUG = 'test-event-slug';

    public function testOneParticipantAsksForTwoTokens(): void
    {
        $app = $this->getTestApp();
        $participantId = $this->createLoginParticipant($app, 'Impatient')->id;

        $outcomes = $this->raceBehindRowLock(
            $app,
            'participant',
            $participantId,
            $this->create($participantId),
            $this->create($participantId),
        );

        self::assertSame(1, $this->countTokens($app));
        $usable = array_filter($outcomes, fn (WorkerOutcome $outcome): bool => $this->isUsable($app, $outcome));
        self::assertCount(1, $usable);
    }

    public function testTwoParticipantsWithOldTokensAskForNewOnes(): void
    {
        $app = $this->getTestApp();
        $oldestToken = $this->persistOldToken($app, $this->createLoginParticipant($app, 'Forgetful'));
        $first = $this->createLoginParticipant($app, 'First');
        $second = $this->createLoginParticipant($app, 'Second');
        $this->persistOldToken($app, $first);
        $this->persistOldToken($app, $second);

        // the purge reads the oldest row first: a creation that deleted its own token before the purge waits here
        // with that token locked, and the other creation purges it next
        $outcomes = $this->raceBehindRowLock(
            $app,
            'device_login_token',
            $oldestToken->id,
            $this->create($first->id),
            $this->create($second->id),
        );

        self::assertSame(2, $this->countTokens($app));
        self::assertTrue($this->isUsable($app, $outcomes[0]));
        self::assertTrue($this->isUsable($app, $outcomes[1]));
    }

    public function testOneTokenIsExchangedTwice(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createLoginParticipant($app, 'Doubled');
        $loginToken = $this->getService($app, DeviceLoginService::class)->create($participant);
        $tokenId = $this->getService($app, DeviceLoginTokenRepository::class)
            ->findByTokenHash(DeviceLoginToken::hashToken($loginToken))
            ?->id;
        self::assertNotNull($tokenId);

        $outcomes = $this->raceBehindRowLock(
            $app,
            'device_login_token',
            $tokenId,
            $this->exchange($loginToken),
            $this->exchange($loginToken),
        );

        $statuses = array_column($outcomes, 'value');
        sort($statuses);
        self::assertSame(['approved', 'expired'], $statuses);
        self::assertSame(
            1,
            $this->getService($app, DeviceSessionRepository::class)->countBy(['participant' => $participant]),
        );
    }

    /**
     * @return Closure(App<ContainerInterface>): string
     */
    private function create(int $participantId): Closure
    {
        return fn (App $app): string => $this->getService($app, DeviceLoginService::class)->create(
            $this->getService($app, ParticipantRepository::class)->getOneBy(['id' => $participantId]),
        );
    }

    /**
     * @return Closure(App<ContainerInterface>): string
     */
    private function exchange(string $loginToken): Closure
    {
        return fn (App $app): string => $this->getService($app, DeviceLoginService::class)->exchange(
            $loginToken,
            $this->getService($app, EventRepository::class)->getOneBy(['slug' => self::EVENT_SLUG]),
        )->status->value;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function isUsable(App $app, WorkerOutcome $outcome): bool
    {
        self::assertNotNull($outcome->value);

        return $this->exchange($outcome->value)($app) === 'approved';
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function countTokens(App $app): int
    {
        return $this->getService($app, DeviceLoginTokenRepository::class)->countBy([]);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createLoginParticipant(App $app, string $nickname): Participant
    {
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, 'device-login-race-key');

        return $this->createPaidIstOnEvent($app, $event, $nickname);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function persistOldToken(App $app, Participant $participant): DeviceLoginToken
    {
        $token = new DeviceLoginToken();
        $token->participant = $participant;
        $token->tokenHash = DeviceLoginToken::hashToken(bin2hex(random_bytes(32)));
        $token->expiresAt = DateTimeUtils::getDateTime('-2 days');
        $token->usedAt = null;
        $this->getService($app, DeviceLoginTokenRepository::class)->persist($token);

        return $token;
    }
}
