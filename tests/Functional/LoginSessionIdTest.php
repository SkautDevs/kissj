<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Application\DateTimeUtils;
use kissj\Event\EventRepository;
use kissj\FlashMessages\FlashMessagesBySession;
use kissj\Participant\Country;
use kissj\Participant\Gender;
use kissj\Skautis\SkautisService;
use kissj\Skautis\SkautisUserData;
use kissj\User\LoginToken;
use kissj\User\LoginTokenRepository;
use kissj\User\User;
use kissj\User\UserService;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class LoginSessionIdTest extends AppTestCase
{
    private const string BASE_URL = '/v2/event/test-event-slug';

    public function testEmailLoginIssuesNewSessionId(): void
    {
        $app = $this->getTestApp();
        $user = $this->registerUser($app, 'session-id-email@example.com');
        $token = $this->createLoginToken($app, $user);
        $before = session_id();
        self::assertNotSame('', $before);

        $response = $app->handle($this->createRequest(self::BASE_URL . '/tryLogin/' . $token));

        self::assertSame(302, $response->getStatusCode());
        self::assertNotSame($before, session_id());
        self::assertSame($user->id, $this->sessionUserId());
    }

    public function testFlashMessagesSurviveLogin(): void
    {
        $app = $this->getTestApp();
        $user = $this->registerUser($app, 'session-id-flash@example.com');
        $token = $this->createLoginToken($app, $user);
        $this->getService($app, FlashMessagesBySession::class)->info('survives login');

        $app->handle($this->createRequest(self::BASE_URL . '/tryLogin/' . $token));

        self::assertContains('survives login', $this->flashed($app));
    }

    public function testSkautisLoginIssuesNewSessionId(): void
    {
        $app = $this->getTestApp();
        $event = $this->getService($app, EventRepository::class)->get(1);
        $before = session_id();
        self::assertNotSame('', $before);

        $user = $this->getService($app, SkautisService::class)->getOrCreateAndLogInSkautisUser(
            new SkautisUserData(
                skautisId: 987654,
                skautisUserName: 'session.id',
                skautisIdPerson: 987655,
                firstName: 'Jan',
                lastName: 'Novák',
                nickName: '',
                birthday: DateTimeUtils::getDateTime('2000-01-01'),
                email: 'session-id-skautis@example.com',
                phone: '',
                street: '',
                city: '',
                postCode: '',
                hasMembership: true,
                unitName: '',
                gender: Gender::Other,
                country: Country::CzechRepublic,
            ),
            $event,
        );

        self::assertNotSame($before, session_id());
        self::assertSame($user->id, $this->sessionUserId());
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function registerUser(App $app, string $email): User
    {
        $event = $this->getService($app, EventRepository::class)->get(1);

        return $this->getService($app, UserService::class)->registerEmailUser($email, $event);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createLoginToken(App $app, User $user): string
    {
        $loginToken = new LoginToken();
        $loginToken->token = bin2hex(random_bytes(16));
        $loginToken->user = $user;
        $loginToken->used = false;
        $this->getService($app, LoginTokenRepository::class)->persist($loginToken);

        return $loginToken->token;
    }

    private function sessionUserId(): int
    {
        $sessionUser = $_SESSION['user'] ?? null;
        self::assertIsArray($sessionUser);
        $userId = $sessionUser['id'] ?? null;
        self::assertIsInt($userId);

        return $userId;
    }
}
