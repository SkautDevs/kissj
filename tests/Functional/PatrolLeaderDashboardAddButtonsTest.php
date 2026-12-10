<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Event\EventRepository;
use kissj\User\UserRepository;
use kissj\User\UserStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AppTestCase;

class PatrolLeaderDashboardAddButtonsTest extends AppTestCase
{
    public function testOpenPatrolLeaderSeesAddButtons(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $leader = $this->createParticipantWithRole($app->getContainer(), 'pl', $event);
        $_SESSION['user'] = ['id' => $leader->getUserButNotNull()->id];

        $response = $this->getTestApp(false)->handle($this->createRequest($this->urlFor($app, 'dashboard', $event)));

        self::assertSame(200, $response->getStatusCode());
        $body = (string)$response->getBody();
        self::assertStringContainsString($this->urlFor($app, 'pl-showAddParticipant', $event), $body);
        self::assertStringContainsString($this->translate($app, 'dashboard.addFromSkautis'), $body);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notOpenStatuses(): iterable
    {
        yield 'closed' => ['closed'];
        yield 'approved' => ['approved'];
        yield 'paid' => ['paid'];
        yield 'cancelled' => ['cancelled'];
    }

    #[DataProvider('notOpenStatuses')]
    public function testNotOpenPatrolLeaderDoesNotSeeAddButtons(string $status): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $leader = $this->createParticipantWithRole($app->getContainer(), 'pl', $event);
        $user = $leader->getUserButNotNull();
        $user->status = UserStatus::from($status);
        $this->getService($app, UserRepository::class)->persist($user);
        $_SESSION['user'] = ['id' => $user->id];

        $response = $this->getTestApp(false)->handle($this->createRequest($this->urlFor($app, 'dashboard', $event)));

        self::assertSame(200, $response->getStatusCode());
        $body = (string)$response->getBody();
        self::assertStringNotContainsString($this->urlFor($app, 'pl-showAddParticipant', $event), $body);
        self::assertStringNotContainsString($this->translate($app, 'dashboard.addFromSkautis'), $body);
    }
}
