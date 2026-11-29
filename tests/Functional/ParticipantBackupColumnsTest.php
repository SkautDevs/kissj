<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Event\EventRepository;
use kissj\Participant\Patrol\PatrolLeaderRepository;
use kissj\Participant\Patrol\PatrolParticipant;
use kissj\Participant\Patrol\PatrolParticipantRepository;
use kissj\User\UserRepository;
use kissj\User\UserStatus;
use LeanMapper\Connection;
use Tests\AppTestCase;

class ParticipantBackupColumnsTest extends AppTestCase
{
    private const string TEST_EVENT_SLUG = 'test-slug';
    private const string BASE_URL = '/v2/event/' . self::TEST_EVENT_SLUG;

    public function testMendPageAndDashboardDoNotRenderInternalIds(): void
    {
        $app = $this->getTestApp();
        $container = $app->getContainer();
        $this->setEventType($container, 'cej', self::TEST_EVENT_SLUG);

        try {
            $participant = $this->createPaidIst($container, 'Zaloha', 'Sloupce');
            $connection = $this->getService($app, Connection::class);
            $connection->query(
                'UPDATE participant SET internal_unique_id = %s, internal_common_id = %s WHERE id = %i',
                'BACKUP-UNIQUE-7F3A',
                'BACKUP-COMMON-7F3A',
                $participant->id,
            );
            $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));

            $mendResponse = $this->loginAdminForEvent($app, $event)
                ->handle($this->createRequest(self::BASE_URL . '/admin/' . $participant->id . '/mend'));
            $_SESSION['user'] = ['id' => $participant->getUserButNotNull()->id];
            $dashboardResponse = $this->getTestApp(false)
                ->handle($this->createRequest(self::BASE_URL . '/participant/dashboard'));

            self::assertSame(200, $mendResponse->getStatusCode());
            self::assertSame(200, $dashboardResponse->getStatusCode());
            foreach ([(string)$mendResponse->getBody(), (string)$dashboardResponse->getBody()] as $body) {
                self::assertStringNotContainsString('BACKUP-UNIQUE-7F3A', $body);
                self::assertStringNotContainsString('BACKUP-COMMON-7F3A', $body);
            }
            self::assertSame(
                'BACKUP-UNIQUE-7F3A',
                $connection->fetchSingle('SELECT internal_unique_id FROM participant WHERE id = %i', $participant->id),
            );
        } finally {
            $this->resetEventToDefault($container, self::TEST_EVENT_SLUG);
        }
    }

    public function testPatrolLeaderMemberListShowsNoSubcampSuffix(): void
    {
        $app = $this->getTestApp();
        $container = $app->getContainer();
        $this->setEventType($container, 'cej', self::TEST_EVENT_SLUG);

        try {
            $patrolLeader = $this->createParticipantWithRole($container, 'pl');
            $user = $patrolLeader->getUserButNotNull();
            $user->status = UserStatus::Paid;
            $this->getService($app, UserRepository::class)->persist($user);
            $patrolLeader = $this->getService($app, PatrolLeaderRepository::class)->get($patrolLeader->id);

            $patrolParticipant = new PatrolParticipant();
            $patrolParticipant->patrolLeader = $patrolLeader;
            $patrolParticipant->firstName = 'Clenka';
            $patrolParticipant->lastName = 'Bezpodtabora';
            $patrolParticipant->subcamp = 'detail.subcamp.sparta';
            $this->getService($app, PatrolParticipantRepository::class)->persist($patrolParticipant);

            $_SESSION['user'] = ['id' => $user->id];
            $response = $this->getTestApp(false)
                ->handle($this->createRequest(self::BASE_URL . '/participant/dashboard'));
            $body = (string)$response->getBody();

            self::assertSame(200, $response->getStatusCode());
            self::assertStringContainsString('Bezpodtabora', $body);
            self::assertStringNotContainsString('Spárta', $body);
            self::assertStringNotContainsString('detail.subcamp.sparta', $body);
        } finally {
            $this->resetEventToDefault($container, self::TEST_EVENT_SLUG);
        }
    }
}
