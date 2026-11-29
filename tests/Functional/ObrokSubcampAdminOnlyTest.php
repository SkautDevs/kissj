<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantService;
use kissj\User\UserRole;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class ObrokSubcampAdminOnlyTest extends AppTestCase
{
    private const string BASE_URL = '/v2/event/obrok37';

    public function testTroopLeaderFormDoesNotRenderSubcamp(): void
    {
        $app = $this->getTestApp();
        $troopLeader = $this->createObrokTroopLeader($app);

        $_SESSION['user'] = ['id' => $troopLeader->getUserButNotNull()->id];
        $app = $this->getTestApp(false);
        $response = $app->handle($this->createRequest(self::BASE_URL . '/participant/showChangeDetails'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringNotContainsString('name="subcamp"', (string) $response->getBody());
    }

    public function testTroopLeaderPostedSubcampIsIgnored(): void
    {
        $app = $this->getTestApp();
        $troopLeader = $this->createObrokTroopLeader($app);

        $_SESSION['user'] = ['id' => $troopLeader->getUserButNotNull()->id];
        $app = $this->getTestApp(false);
        $app->handle($this->createRequest(
            self::BASE_URL . '/participant/changeDetails',
            'POST',
            ['firstName' => 'Tina', 'lastName' => 'Leader', 'subcamp' => 'orange'],
        ));

        $fresh = $this->getFreshParticipant($app, $troopLeader);
        self::assertSame('Tina', $fresh->firstName);
        self::assertNull($fresh->subcamp);
    }

    public function testRequiredAdminOnlyItemDoesNotBlockClose(): void
    {
        $app = $this->getTestApp();
        $troopLeader = $this->createObrokTroopLeader($app);
        $ca = $troopLeader->getUserButNotNull()->event->eventType->getContentArbiterTroopLeader();
        $ca->subcamp->required = true;

        $invalidItems = $this->getService($app, ParticipantService::class)
            ->getInvalidItemsForClose($this->getFreshParticipant($app, $troopLeader), $ca);

        self::assertNotContains($ca->subcamp, $invalidItems);
    }

    public function testAdminCanSetSubcamp(): void
    {
        $app = $this->getTestApp();
        $troopLeader = $this->createObrokTroopLeader($app);

        $app = $this->loginAdminForEvent($app, $troopLeader->getUserButNotNull()->event, UserRole::Admin);
        $app->handle($this->createRequest(
            self::BASE_URL . '/admin/' . $troopLeader->id . '/changeDetails',
            'POST',
            ['firstName' => 'Tina', 'subcamp' => 'green'],
        ));

        self::assertSame('green', $this->getFreshParticipant($app, $troopLeader)->subcamp);
    }

    public function testAdminSavingUnassignedLeaderKeepsSubcampEmpty(): void
    {
        $app = $this->getTestApp();
        $troopLeader = $this->createObrokTroopLeader($app);
        $event = $troopLeader->getUserButNotNull()->event;

        $app = $this->loginAdminForEvent($app, $event, UserRole::Admin);
        $page = $app->handle($this->createRequest(self::BASE_URL . '/admin/' . $troopLeader->id . '/showDetails'));

        self::assertSame(200, $page->getStatusCode());
        self::assertMatchesRegularExpression(
            '~<select[^>]*name="subcamp"[^>]*>\s*<option\s+value=""~',
            (string) $page->getBody(),
        );

        $app->handle($this->createRequest(
            self::BASE_URL . '/admin/' . $troopLeader->id . '/changeDetails',
            'POST',
            ['firstName' => 'Tina', 'subcamp' => ''],
        ));

        self::assertNull($this->getFreshParticipant($app, $troopLeader)->subcamp);
    }

    public function testTroopLeaderDetailsShowSubcampLabel(): void
    {
        $app = $this->getTestApp();
        $troopLeader = $this->createObrokTroopLeader($app);
        $troopLeader->subcamp = 'purple';
        $this->getService($app, ParticipantRepository::class)->persist($troopLeader);

        $_SESSION['user'] = ['id' => $troopLeader->getUserButNotNull()->id];
        $app = $this->getTestApp(false);
        $response = $app->handle($this->createRequest(self::BASE_URL . '/participant/dashboard'));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Fialový', (string) $response->getBody());
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createObrokTroopLeader(App $app): Participant
    {
        return $this->createParticipantWithRole($app->getContainer(), 'tl', $this->getObrokTestEvent($app));
    }
}
