<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\ApiClient\ApiClientType;
use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRole;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeEnrolment;
use kissj\Programme\ProgrammeEnrolmentRepository;
use kissj\Programme\ProgrammeRepository;
use kissj\User\UserStatus;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class ProgrammeApiAutoenrolledParticipantsTest extends AppTestCase
{
    private const string API_KEY = 'programme-api-autoenrolled-participants-key';
    private const string QUERY_COUNT_API_KEY = 'programme-api-autoenrolled-participants-query-count-key';

    public function testAutoenrolledProgrammeListsEveryoneOfItsRolesInItsSubcamps(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app, self::API_KEY);
        $programme = $this->createAutoenrolledProgramme(
            $app,
            $event,
            [ParticipantRole::TroopLeader, ParticipantRole::TroopParticipant],
            ['orange'],
        );
        $orangeLeader = $this->createSubcampParticipant($app, $event, 'tl', 'orange', UserStatus::Paid);
        $orangeMember = $this->createTroopMember($app, $event, $orangeLeader, 'green');
        $greenLeader = $this->createSubcampParticipant($app, $event, 'tl', 'green', UserStatus::Paid);
        $this->createTroopMember($app, $event, $greenLeader, 'orange');
        $this->createSubcampParticipant($app, $event, 'tp', 'orange', UserStatus::Paid);
        $this->createSubcampParticipant($app, $event, 'tl', null, UserStatus::Paid);
        $this->createSubcampParticipant($app, $event, 'ist', 'orange', UserStatus::Paid);
        $this->createSubcampParticipant($app, $event, 'tl', 'orange', UserStatus::Cancelled);
        $openLeader = $this->createSubcampParticipant($app, $event, 'tl', 'orange', UserStatus::Open);

        $response = $app->handle($this->createApiRequest($this->pathOf($programme), self::API_KEY));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['participantIds' => [$orangeLeader->id, $orangeMember->id, $openLeader->id]],
            $this->decodeJson($response),
        );
    }

    public function testAutoenrolledProgrammeNamingNoSubcampsListsEveryoneOfItsRoles(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app, self::API_KEY);
        $programme = $this->createAutoenrolledProgramme($app, $event, [ParticipantRole::Ist], []);
        $unassigned = $this->createSubcampParticipant($app, $event, 'ist', null, UserStatus::Approved);
        $orange = $this->createSubcampParticipant($app, $event, 'ist', 'orange', UserStatus::Closed);
        $this->createSubcampParticipant($app, $event, 'tl', 'orange', UserStatus::Paid);
        $this->createPaidIstOnEvent(
            $app,
            $this->getTypedTestEvent($app, 'default', 'autoenrolled-participants-elsewhere'),
            'Elsewhere',
        );

        $response = $app->handle($this->createApiRequest($this->pathOf($programme), self::API_KEY));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['participantIds' => [$unassigned->id, $orange->id]], $this->decodeJson($response));
    }

    public function testAutoenrolledProgrammeListsItsAudienceNotItsEnrolmentRows(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app, self::API_KEY);
        $programme = $this->createAutoenrolledProgramme($app, $event, [ParticipantRole::TroopLeader], ['green']);
        $green = $this->createSubcampParticipant($app, $event, 'tl', 'green', UserStatus::Paid);
        $orange = $this->createSubcampParticipant($app, $event, 'tl', 'orange', UserStatus::Paid);
        $this->enrol($app, $programme, $orange);
        $this->enrol($app, $programme, $this->createPatrolMemberOnEvent($app, $event, 'Enrolled'));

        $response = $app->handle($this->createApiRequest($this->pathOf($programme), self::API_KEY));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['participantIds' => [$green->id]], $this->decodeJson($response));
    }

    public function testIstOwnSubcampDoesNotPlaceItInASubcamp(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app, self::API_KEY);
        $programme = $this->createAutoenrolledProgramme($app, $event, [ParticipantRole::Ist], ['orange']);
        $this->createSubcampParticipant($app, $event, 'ist', 'orange', UserStatus::Paid);

        $response = $app->handle($this->createApiRequest($this->pathOf($programme), self::API_KEY));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['participantIds' => []], $this->decodeJson($response));
    }

    public function testAutoenrolledProgrammeLeavesOutParticipantsWithoutTheirOwnLogin(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app, self::API_KEY);
        $programme = $this->createAutoenrolledProgramme(
            $app,
            $event,
            [ParticipantRole::PatrolLeader, ParticipantRole::PatrolParticipant],
            [],
        );
        $member = $this->createPatrolMemberOnEvent($app, $event, 'Vlk');

        $response = $app->handle($this->createApiRequest($this->pathOf($programme), self::API_KEY));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['participantIds' => [$member->patrolLeader->id]], $this->decodeJson($response));
    }

    public function testAutoenrolledProgrammeWithoutRolesListsNobody(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app, self::API_KEY);
        $programme = $this->createAutoenrolledProgramme($app, $event, [], []);
        $this->createSubcampParticipant($app, $event, 'ist', null, UserStatus::Paid);
        $this->createSubcampParticipant($app, $event, 'tl', 'orange', UserStatus::Paid);

        $response = $app->handle($this->createApiRequest($this->pathOf($programme), self::API_KEY));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['participantIds' => []], $this->decodeJson($response));
    }

    public function testPatrolLeaderCountsInItsOwnSubcamp(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app, self::API_KEY);
        $programme = $this->createAutoenrolledProgramme($app, $event, [ParticipantRole::PatrolLeader], ['orange']);
        $orange = $this->createSubcampParticipant($app, $event, 'pl', 'orange', UserStatus::Paid);
        $this->createSubcampParticipant($app, $event, 'pl', 'green', UserStatus::Paid);

        $response = $app->handle($this->createApiRequest($this->pathOf($programme), self::API_KEY));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['participantIds' => [$orange->id]], $this->decodeJson($response));
    }

    public function testQueryCountDoesNotGrowWithParticipants(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app, self::QUERY_COUNT_API_KEY);
        $programme = $this->createAutoenrolledProgramme(
            $app,
            $event,
            [ParticipantRole::TroopLeader, ParticipantRole::TroopParticipant],
            ['orange'],
        );
        $queryCounter = $this->attachQueryCounter($app);
        $request = $this->createApiRequest($this->pathOf($programme), self::QUERY_COUNT_API_KEY);

        $leader = $this->createSubcampParticipant($app, $event, 'tl', 'orange', UserStatus::Paid);
        $firstMember = $this->createTroopMember($app, $event, $leader);
        $queriesWithTwoParticipants = $this->countQueriesOf($app, $queryCounter, $request);

        $secondMember = $this->createTroopMember($app, $event, $leader);
        $secondLeader = $this->createSubcampParticipant($app, $event, 'tl', 'orange', UserStatus::Open);
        $thirdMember = $this->createTroopMember($app, $event, $secondLeader);
        $queriesWithFiveParticipants = $this->countQueriesOf($app, $queryCounter, $request);

        $response = $app->handle($request);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['participantIds' => [
                $leader->id,
                $firstMember->id,
                $secondMember->id,
                $secondLeader->id,
                $thirdMember->id,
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
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, $apiKey);

        return $event;
    }

    /**
     * @param App<ContainerInterface> $app
     * @param list<ParticipantRole> $roles
     * @param list<string> $subcamps
     */
    private function createAutoenrolledProgramme(App $app, Event $event, array $roles, array $subcamps): Programme
    {
        $programme = new Programme();
        $programme->name = 'autoenrolled programme';
        $programme->description = 'description';
        $programme->start = DateTimeUtils::getDateTime('2030-01-01 10:00');
        $programme->end = DateTimeUtils::getDateTime('2030-01-01 12:00');
        $programme->capacity = 10;
        $programme->isAutoenrolled = true;
        $programme->event = $event;
        $programme->section = $this->createProgrammeSection($app->getContainer(), $event);
        $programme->roles = $roles;
        $programme->subcamps = $subcamps;
        $programme->programmePlace = null;
        $this->getService($app, ProgrammeRepository::class)->persist($programme);

        return $programme;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function enrol(App $app, Programme $programme, Participant $participant): void
    {
        $enrolment = new ProgrammeEnrolment();
        $enrolment->programme = $programme;
        $enrolment->participant = $participant;
        $this->getService($app, ProgrammeEnrolmentRepository::class)->persist($enrolment);
    }

    private function pathOf(Programme $programme): string
    {
        return '/v3/programme/' . $programme->id . '/participants';
    }
}
