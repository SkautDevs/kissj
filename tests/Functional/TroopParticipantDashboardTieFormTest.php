<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Event\EventRepository;
use kissj\User\UserRepository;
use kissj\User\UserStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AppTestCase;

class TroopParticipantDashboardTieFormTest extends AppTestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function statusesWithTieFormVisibility(): iterable
    {
        yield 'open' => ['open', true];
        yield 'closed' => ['closed', true];
        yield 'approved' => ['approved', false];
        yield 'paid' => ['paid', false];
        yield 'cancelled' => ['cancelled', false];
    }

    #[DataProvider('statusesWithTieFormVisibility')]
    public function testUntiedTroopParticipantSeesTieFormOnlyWhenTieIsAllowed(string $status, bool $visible): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $participant = $this->createParticipantWithRole($app->getContainer(), 'tp', $event);
        $user = $participant->getUserButNotNull();
        $user->status = UserStatus::from($status);
        $this->getService($app, UserRepository::class)->persist($user);
        $_SESSION['user'] = ['id' => $user->id];

        $response = $this->getTestApp(false)->handle($this->createRequest($this->urlFor($app, 'dashboard', $event)));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            $visible,
            str_contains((string)$response->getBody(), $this->urlFor($app, 'tie-tp-by-tp', $event)),
        );
    }
}
