<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\User\UserRole;
use kissj\User\UserStatus;
use Psr\Container\ContainerInterface;
use Slim\App;
use Slim\Exception\HttpNotFoundException;
use Slim\Interfaces\RouteInterface;
use Tests\AppTestCase;

class LandingHomeTest extends AppTestCase
{
    public function testAnonymousGoesToLogin(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);

        $this->assertLandingRedirectsTo($app, $event, 'loginAskEmail');
    }

    public function testUserWithoutRoleGoesToRoleChoice(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $user = $this->createUser($app, $event, UserStatus::WithoutRole);
        $_SESSION['user'] = ['id' => $user->id];

        $this->assertLandingRedirectsTo($this->getTestApp(false), $event, 'chooseRole');
    }

    public function testParticipantGoesToDashboard(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $user = $this->createUser($app, $event, UserStatus::Open);
        $_SESSION['user'] = ['id' => $user->id];

        $this->assertLandingRedirectsTo($this->getTestApp(false), $event, 'dashboard');
    }

    public function testAdminGoesToAdminDashboard(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);

        $this->assertLandingRedirectsTo($this->loginAdminForEvent($app, $event), $event, 'admin-dashboard');
    }

    public function testProgrammeAdminGoesToProgrammes(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $app = $this->loginAdminForEvent($app, $event, UserRole::ProgrammeAdmin);

        $this->assertLandingRedirectsTo($app, $event, 'admin-programmes');
    }

    public function testGetDashboardRouteIsGone(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);

        $routeNames = array_map(
            static fn (RouteInterface $route): ?string => $route->getName(),
            array_values($app->getRouteCollector()->getRoutes()),
        );
        self::assertNotContains('getDashboard', $routeNames);

        $this->expectException(HttpNotFoundException::class);
        $app->handle($this->createRequest($this->urlFor($app, 'landing', $event) . '/getDashboard'));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function assertLandingRedirectsTo(App $app, Event $event, string $routeName): void
    {
        $response = $app->handle($this->createRequest($this->urlFor($app, 'landing', $event)));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame($this->urlFor($app, $routeName, $event), $response->getHeaderLine('Location'));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function getEvent(App $app): Event
    {
        return $this->getTestSlugEvent($this->getService($app, EventRepository::class));
    }
}
