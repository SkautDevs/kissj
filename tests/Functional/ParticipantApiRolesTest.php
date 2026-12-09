<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\ApiClient\ApiClientType;
use kissj\Event\Event;
use kissj\Participant\Participant;
use kissj\User\UserRepository;
use kissj\User\UserRole;
use kissj\User\UserStatus;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class ParticipantApiRolesTest extends AppTestCase
{
    private const string PATH = '/v3/participant/roles';
    private const string EVENT_SLUG = 'participant-api-roles-event';
    private const string API_KEY = 'participant-api-roles-key';
    private const string OTHER_EVENT_SLUG = 'participant-api-roles-other-event';
    private const string QUERY_COUNT_EVENT_SLUG = 'participant-api-roles-query-count-event';
    private const string QUERY_COUNT_API_KEY = 'participant-api-roles-query-count-key';

    public function testRolesListParticipantIdsByRole(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app, self::EVENT_SLUG, self::API_KEY);
        $first = $this->createParticipantOnEvent($app, $event, 'ist', UserStatus::Paid);
        $leader = $this->createParticipantOnEvent($app, $event, 'tl', UserStatus::Paid);
        $second = $this->createParticipantOnEvent($app, $event, 'ist', UserStatus::Paid);

        $response = $app->handle($this->createApiRequest(self::PATH, self::API_KEY));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(
            ['roles' => [
                ['role' => 'tl', 'participantIds' => [$leader->id]],
                ['role' => 'ist', 'participantIds' => [$first->id, $second->id]],
            ]],
            $this->decodeJson($response),
        );
    }

    public function testEventWithoutParticipantsAnswersAnEmptyList(): void
    {
        $app = $this->getTestApp();
        $this->getAuthorizedEvent($app, self::EVENT_SLUG, self::API_KEY);

        $response = $app->handle($this->createApiRequest(self::PATH, self::API_KEY));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"roles":[]}', (string)$response->getBody());
    }

    public function testEveryStatusButCancelledIsListed(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app, self::EVENT_SLUG, self::API_KEY);
        $open = $this->createParticipantOnEvent($app, $event, 'ist', UserStatus::Open);
        $closed = $this->createParticipantOnEvent($app, $event, 'ist', UserStatus::Closed);
        $approved = $this->createParticipantOnEvent($app, $event, 'ist', UserStatus::Approved);
        $paid = $this->createParticipantOnEvent($app, $event, 'ist', UserStatus::Paid);
        $this->createParticipantOnEvent($app, $event, 'ist', UserStatus::Cancelled);
        $this->createParticipantOnEvent($app, $event, 'ist', UserStatus::WithoutRole);

        $response = $app->handle($this->createApiRequest(self::PATH, self::API_KEY));

        self::assertSame(200, $response->getStatusCode());
        $listedIds = $this->listedIdsByRole($this->decodeJson($response));
        self::assertSame(
            ['ist' => [$open->id, $closed->id, $approved->id, $paid->id]],
            $listedIds,
        );
    }

    public function testPatrolParticipantIsNotListedButItsLeaderIs(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app, self::EVENT_SLUG, self::API_KEY);
        $member = $this->createPatrolMemberOnEvent($app, $event, 'Vlk');
        $leader = $member->patrolLeader;

        $response = $app->handle($this->createApiRequest(self::PATH, self::API_KEY));

        self::assertSame(200, $response->getStatusCode());
        $listedIds = $this->listedIdsByRole($this->decodeJson($response));
        self::assertSame(['pl' => [$leader->id]], $listedIds);
        foreach ($listedIds as $ids) {
            self::assertNotContains($member->id, $ids);
        }
    }

    public function testParticipantsOfAnotherEventAreNotListed(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app, self::EVENT_SLUG, self::API_KEY);
        $otherEvent = $this->getTypedTestEvent($app, 'default', self::OTHER_EVENT_SLUG);
        $own = $this->createParticipantOnEvent($app, $event, 'ist', UserStatus::Paid);
        $foreign = $this->createParticipantOnEvent($app, $otherEvent, 'ist', UserStatus::Paid);

        $response = $app->handle($this->createApiRequest(self::PATH, self::API_KEY));

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeJson($response);
        self::assertSame(['roles' => [['role' => 'ist', 'participantIds' => [$own->id]]]], $body);
        foreach ($this->listedIdsByRole($body) as $ids) {
            self::assertNotContains($foreign->id, $ids);
        }
    }

    public function testParticipantOfANonParticipantUserIsNotListed(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app, self::EVENT_SLUG, self::API_KEY);
        $participant = $this->createParticipantOnEvent($app, $event, 'ist', UserStatus::Paid);
        $ofAdmin = $this->createParticipantOnEvent($app, $event, 'ist', UserStatus::Paid);
        $adminUser = $ofAdmin->getUserButNotNull();
        $adminUser->role = UserRole::Admin;
        $this->getService($app, UserRepository::class)->persist($adminUser);

        $response = $app->handle($this->createApiRequest(self::PATH, self::API_KEY));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['ist' => [$participant->id]], $this->listedIdsByRole($this->decodeJson($response)));
    }

    public function testMissingKeyIs401(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app, self::EVENT_SLUG, self::API_KEY);
        $this->createParticipantOnEvent($app, $event, 'ist', UserStatus::Paid);

        $response = $app->handle($this->createRequest(self::PATH));

        self::assertSame(401, $response->getStatusCode());
        self::assertStringStartsWith('Unauthorized', (string)$response->getBody());
    }

    public function testQueryCountDoesNotGrowWithParticipants(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app, self::QUERY_COUNT_EVENT_SLUG, self::QUERY_COUNT_API_KEY);
        $queryCounter = $this->attachQueryCounter($app);
        $request = $this->createApiRequest(self::PATH, self::QUERY_COUNT_API_KEY);

        $this->createParticipantOnEvent($app, $event, 'ist', UserStatus::Paid);
        $this->createParticipantOnEvent($app, $event, 'ist', UserStatus::Paid);
        $queriesWithTwoParticipants = $this->countQueriesOf($app, $queryCounter, $request);

        $this->createParticipantOnEvent($app, $event, 'tl', UserStatus::Paid);
        $this->createParticipantOnEvent($app, $event, 'ist', UserStatus::Open);
        $this->createParticipantOnEvent($app, $event, 'guest', UserStatus::Approved);
        $queriesWithFiveParticipants = $this->countQueriesOf($app, $queryCounter, $request);

        $response = $app->handle($request);
        self::assertSame(200, $response->getStatusCode());
        $listedIds = $this->listedIdsByRole($this->decodeJson($response));
        self::assertSame(['tl', 'ist', 'guest'], array_keys($listedIds));
        self::assertSame(5, array_sum(array_map(count(...), $listedIds)));
        self::assertSame($queriesWithTwoParticipants, $queriesWithFiveParticipants);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function getAuthorizedEvent(App $app, string $slug, string $apiKey): Event
    {
        $event = $this->getTypedTestEvent($app, 'default', $slug);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, $apiKey);

        return $event;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createParticipantOnEvent(
        App $app,
        Event $event,
        string $role,
        UserStatus $status,
    ): Participant {
        $participant = $this->createParticipantWithRole($app->getContainer(), $role, $event);
        $user = $participant->getUserButNotNull();
        $user->status = $status;
        $this->getService($app, UserRepository::class)->persist($user);

        return $participant;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, list<int>>
     */
    private function listedIdsByRole(array $body): array
    {
        self::assertIsArray($body['roles']);
        $listedIds = [];
        foreach ($body['roles'] as $group) {
            self::assertIsArray($group);
            self::assertIsString($group['role']);
            self::assertIsArray($group['participantIds']);
            self::assertContainsOnlyInt($group['participantIds']);
            /** @var list<int> $participantIds */
            $participantIds = $group['participantIds'];
            $listedIds[$group['role']] = $participantIds;
        }

        return $listedIds;
    }
}
