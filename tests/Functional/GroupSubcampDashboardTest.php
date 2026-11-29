<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Participant\ParticipantRepository;
use Tests\AppTestCase;

class GroupSubcampDashboardTest extends AppTestCase
{
    public function testTroopMemberDashboardShowsGroupSubcamp(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $leader = $this->createParticipantWithRole($app->getContainer(), 'tl', $event);
        $leader->subcamp = 'orange';
        $this->getService($app, ParticipantRepository::class)->persist($leader);
        $member = $this->createParticipantWithRole($app->getContainer(), 'tp', $event);
        $this->tieToTroop($app, $member, $leader);

        $_SESSION['user'] = ['id' => $member->getUserButNotNull()->id];
        $app = $this->getTestApp(false);
        $response = $app->handle($this->createRequest('/v2/event/obrok37/participant/dashboard'));

        self::assertSame(200, $response->getStatusCode());
        $body = (string) $response->getBody();
        self::assertStringContainsString('Subcamp', $body);
        self::assertStringContainsString('Oranžový', $body);
    }
}
