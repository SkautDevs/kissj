<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Event\Event;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantService;
use kissj\Participant\RoleChangeResult;
use kissj\User\UserRepository;
use kissj\User\UserStatus;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class ParticipantApiSubcampsTest extends AppTestCase
{
    private const string PATH = '/v3/participant/subcamps';
    private const string API_KEY = 'participant-api-subcamps-key';
    private const string QUERY_COUNT_API_KEY = 'participant-api-subcamps-query-count-key';

    public function testSubcampsListParticipantIdsInOptionOrder(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app, self::API_KEY);
        $green = $this->createSubcampParticipant($app, $event, 'tl', 'green', UserStatus::Paid);
        $orangeLeader = $this->createSubcampParticipant($app, $event, 'tl', 'orange', UserStatus::Paid);
        $orangeMember = $this->createTroopMember($app, $event, $orangeLeader);
        $this->createSubcampParticipant($app, $event, 'ist', null, UserStatus::Paid);
        $this->createSubcampParticipant($app, $event, 'tl', 'white', UserStatus::Cancelled);

        $response = $app->handle($this->createApiRequest(self::PATH, self::API_KEY));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(
            ['subcamps' => [
                ['subcamp' => 'orange', 'participantIds' => [$orangeLeader->id, $orangeMember->id]],
                ['subcamp' => 'green', 'participantIds' => [$green->id]],
            ]],
            $this->decodeJson($response),
        );
    }

    public function testTroopMemberCountsOnlyUnderItsLeadersSubcamp(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app, self::API_KEY);
        $unassignedLeader = $this->createSubcampParticipant($app, $event, 'tl', null, UserStatus::Paid);
        $this->createTroopMember($app, $event, $unassignedLeader, 'green');
        $orangeLeader = $this->createSubcampParticipant($app, $event, 'tl', 'orange', UserStatus::Paid);
        $orangeMember = $this->createTroopMember($app, $event, $orangeLeader, 'green');

        $response = $app->handle($this->createApiRequest(self::PATH, self::API_KEY));

        self::assertSame(
            ['subcamps' => [
                ['subcamp' => 'orange', 'participantIds' => [$orangeLeader->id, $orangeMember->id]],
            ]],
            $this->decodeJson($response),
        );
    }

    public function testFormerTroopLeaderChangedToIstIsLeftOut(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app, self::API_KEY);
        $this->mutateEventForTest($app->getContainer(), $event, ['allowTroops' => true, 'allowIsts' => true]);
        $formerLeader = $this->createSubcampParticipant($app, $event, 'tl', 'orange', UserStatus::Open);
        $greenLeader = $this->createSubcampParticipant($app, $event, 'tl', 'green', UserStatus::Open);

        $result = $this->getService($app, ParticipantService::class)->tryChangeRole('ist', $formerLeader, $event);
        $response = $app->handle($this->createApiRequest(self::PATH, self::API_KEY));

        self::assertSame(RoleChangeResult::Success, $result);
        self::assertSame(
            ['subcamps' => [
                ['subcamp' => 'green', 'participantIds' => [$greenLeader->id]],
            ]],
            $this->decodeJson($response),
        );
    }

    public function testWireFormat(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app, self::API_KEY);
        $leader = $this->createSubcampParticipant($app, $event, 'tl', 'purple', UserStatus::Open);

        $response = $app->handle($this->createApiRequest(self::PATH, self::API_KEY));

        self::assertSame(
            '{"subcamps":[{"subcamp":"purple","participantIds":[' . $leader->id . ']}]}',
            (string)$response->getBody(),
        );
    }

    public function testEventWithoutSubcampsAnswersAnEmptyList(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app, self::API_KEY);
        $this->createSubcampParticipant($app, $event, 'ist', null, UserStatus::Paid);

        $response = $app->handle($this->createApiRequest(self::PATH, self::API_KEY));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"subcamps":[]}', (string)$response->getBody());
    }

    public function testMissingKeyIs401(): void
    {
        $app = $this->getTestApp();
        $this->getAuthorizedEvent($app, self::API_KEY);

        $response = $app->handle($this->createRequest(self::PATH));

        self::assertSame(401, $response->getStatusCode());
        self::assertStringStartsWith('Unauthorized', (string)$response->getBody());
    }

    public function testQueryCountDoesNotGrowWithParticipants(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app, self::QUERY_COUNT_API_KEY);
        $queryCounter = $this->attachQueryCounter($app);
        $request = $this->createApiRequest(self::PATH, self::QUERY_COUNT_API_KEY);

        $leader = $this->createSubcampParticipant($app, $event, 'tl', 'orange', UserStatus::Paid);
        $firstMember = $this->createTroopMember($app, $event, $leader);
        $queriesWithTwoParticipants = $this->countQueriesOf($app, $queryCounter, $request);

        $secondMember = $this->createTroopMember($app, $event, $leader);
        $greenLeader = $this->createSubcampParticipant($app, $event, 'tl', 'green', UserStatus::Open);
        $this->createSubcampParticipant($app, $event, 'ist', null, UserStatus::Approved);
        $queriesWithFiveParticipants = $this->countQueriesOf($app, $queryCounter, $request);

        $response = $app->handle($request);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['subcamps' => [
                ['subcamp' => 'orange', 'participantIds' => [$leader->id, $firstMember->id, $secondMember->id]],
                ['subcamp' => 'green', 'participantIds' => [$greenLeader->id]],
            ]],
            $this->decodeJson($response),
        );
        self::assertSame($queriesWithTwoParticipants, $queriesWithFiveParticipants);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function getAuthorizedEvent(App $app, string $apiKey): Event
    {
        $event = $this->getObrokTestEvent($app);
        $this->mutateEventForTest($app->getContainer(), $event, ['apiKeyEvent' => $apiKey]);

        return $event;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createSubcampParticipant(
        App $app,
        Event $event,
        string $role,
        ?string $subcamp,
        UserStatus $status,
    ): Participant {
        $participant = $this->createParticipantWithRole($app->getContainer(), $role, $event);
        $participant->subcamp = $subcamp;
        $this->getService($app, ParticipantRepository::class)->persist($participant);
        $user = $participant->getUserButNotNull();
        $user->status = $status;
        $this->getService($app, UserRepository::class)->persist($user);

        return $participant;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createTroopMember(
        App $app,
        Event $event,
        Participant $leader,
        ?string $ownSubcamp = null,
    ): Participant {
        $member = $this->createSubcampParticipant($app, $event, 'tp', $ownSubcamp, UserStatus::Paid);
        $this->tieToTroop($app, $member, $leader);

        return $member;
    }
}
