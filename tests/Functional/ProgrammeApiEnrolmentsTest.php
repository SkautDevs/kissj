<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\ApiClient\ApiClientType;
use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Participant\ParticipantRole;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeEnrolmentRepository;
use kissj\Programme\ProgrammeEnrolmentService;
use kissj\Programme\ProgrammeRepository;
use kissj\User\UserStatus;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class ProgrammeApiEnrolmentsTest extends AppTestCase
{
    private const string PATH = '/v3/programme/enrolments';
    private const string API_KEY = 'programme-api-enrolments-key';
    private const string OTHER_EVENT_SLUG = 'programme-api-enrolments-other-event';

    public function testEnrolmentsListEveryPaidParticipantWithItsProgrammes(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app);
        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);
        $first = $this->createProgramme($app, $event, 'first');
        $second = $this->createProgramme($app, $event, 'second');
        $leader = $this->createSubcampParticipant($app, $event, 'tl', 'green', UserStatus::Paid);
        $ist = $this->createSubcampParticipant($app, $event, 'ist', null, UserStatus::Paid);
        $enrolmentRepository->create($second, $leader);
        $enrolmentRepository->create($first, $leader);

        $response = $app->handle($this->createApiRequest(self::PATH, self::API_KEY));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(
            '{"participants":['
            . '{"id":' . $leader->id . ',"role":"tl","subcamp":"green","programmeIds":['
            . $first->id . ',' . $second->id . ']},'
            . '{"id":' . $ist->id . ',"role":"ist","subcamp":null,"programmeIds":[]}'
            . ']}',
            (string)$response->getBody(),
        );
    }

    public function testOnlyPaidParticipantsAreListed(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app);
        $paid = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Open);
        $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Closed);
        $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Cancelled);

        self::assertSame([$paid->id], array_column($this->readParticipants($app), 'id'));
    }

    public function testAPatrolMemberIsNotListedButItsLeaderIs(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app);
        $member = $this->createPatrolMemberOnEvent($app, $event, 'Vlk');
        $programme = $this->createProgramme($app, $event, 'patrol');
        $this->getService($app, ProgrammeEnrolmentRepository::class)->create($programme, $member);

        self::assertSame(
            [['id' => $member->patrolLeader->id, 'role' => 'pl', 'subcamp' => null, 'programmeIds' => []]],
            $this->readParticipants($app),
        );
    }

    public function testATroopMemberCarriesItsLeadersSubcamp(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app);
        $leader = $this->createSubcampParticipant($app, $event, 'tl', 'orange', UserStatus::Paid);
        $member = $this->createTroopMember($app, $event, $leader, 'green');

        self::assertSame(
            [
                ['id' => $leader->id, 'role' => 'tl', 'subcamp' => 'orange', 'programmeIds' => []],
                ['id' => $member->id, 'role' => 'tp', 'subcamp' => 'orange', 'programmeIds' => []],
            ],
            $this->readParticipants($app),
        );
    }

    public function testAnAdminsAssignmentIsListed(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $programme = $this->createProgramme($app, $event, 'assigned');
        $this->getService($app, ProgrammeEnrolmentService::class)->adminAssign($programme, $ist);

        self::assertSame([[$programme->id]], array_column($this->readParticipants($app), 'programmeIds'));
    }

    public function testWithdrawnEnrolmentsAndDeletedProgrammesAreLeftOut(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app);
        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $kept = $this->createProgramme($app, $event, 'kept');
        $withdrawn = $this->createProgramme($app, $event, 'withdrawn');
        $deleted = $this->createProgramme($app, $event, 'deleted');
        $enrolmentRepository->create($kept, $ist);
        $enrolmentRepository->softDelete(
            $enrolmentRepository->create($withdrawn, $ist),
            DateTimeUtils::getDateTime(),
        );
        // only the programme is deleted: its enrolment stays active and must be left out by the read itself
        $enrolmentRepository->create($deleted, $ist);
        $deleted->deletedAt = DateTimeUtils::getDateTime();
        $this->getService($app, ProgrammeRepository::class)->persist($deleted);

        self::assertSame([[$kept->id]], array_column($this->readParticipants($app), 'programmeIds'));
    }

    public function testAStrayEnrolmentOfAnAutoenrolledProgrammeIsLeftOut(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app);
        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $chosen = $this->createProgramme($app, $event, 'chosen');
        $ceremony = $this->createProgramme($app, $event, 'ceremony');
        $ceremony->isAutoenrolled = true;
        $this->getService($app, ProgrammeRepository::class)->persist($ceremony);
        $enrolmentRepository->create($chosen, $ist);
        $enrolmentRepository->create($ceremony, $ist);

        self::assertSame([[$chosen->id]], array_column($this->readParticipants($app), 'programmeIds'));
    }

    public function testParticipantsOfAnotherEventAreNotListed(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app);
        $own = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $otherEvent = $this->getTypedTestEvent($app, 'default', self::OTHER_EVENT_SLUG);
        $this->createParticipantWithStatus($app, 'ist', $otherEvent, UserStatus::Paid);

        self::assertSame([$own->id], array_column($this->readParticipants($app), 'id'));
    }

    public function testAnEventWithoutParticipantsAnswersAnEmptyList(): void
    {
        $app = $this->getTestApp();
        $this->getAuthorizedEvent($app);

        $response = $app->handle($this->createApiRequest(self::PATH, self::API_KEY));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"participants":[]}', (string)$response->getBody());
    }

    public function testQueryCountDoesNotGrowWithParticipants(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app);
        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);
        $programmes = [
            $this->createProgramme($app, $event, 'query count first'),
            $this->createProgramme($app, $event, 'query count second'),
        ];
        $queryCounter = $this->attachQueryCounter($app);
        $request = $this->createApiRequest(self::PATH, self::API_KEY);

        $leader = $this->createSubcampParticipant($app, $event, 'tl', 'orange', UserStatus::Paid);
        $enrolmentRepository->create($programmes[0], $leader);
        $queriesWithOneParticipant = $this->countQueriesOf($app, $queryCounter, $request);

        $members = [
            $this->createTroopMember($app, $event, $leader),
            $this->createTroopMember($app, $event, $leader),
            $this->createTroopMember($app, $event, $leader),
        ];
        foreach ($members as $member) {
            $enrolmentRepository->create($programmes[0], $member);
            $enrolmentRepository->create($programmes[1], $member);
        }
        $queriesWithFourParticipants = $this->countQueriesOf($app, $queryCounter, $request);

        self::assertCount(4, $this->readParticipants($app));
        self::assertSame($queriesWithOneParticipant, $queriesWithFourParticipants);
    }

    public function testMissingKeyIs401(): void
    {
        $app = $this->getTestApp();
        $this->getAuthorizedEvent($app);

        $response = $app->handle($this->createRequest(self::PATH));

        self::assertSame(401, $response->getStatusCode());
        self::assertStringStartsWith('Unauthorized', (string)$response->getBody());
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function getAuthorizedEvent(App $app): Event
    {
        $event = $this->getObrokTestEvent($app);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, self::API_KEY);

        return $event;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createProgramme(App $app, Event $event, string $name): Programme
    {
        $programme = new Programme();
        $programme->name = $name;
        $programme->description = 'description of ' . $name;
        $programme->start = DateTimeUtils::getDateTime('2027-06-06 08:00');
        $programme->end = DateTimeUtils::getDateTime('2027-06-06 10:00');
        $programme->capacity = 10;
        $programme->isAutoenrolled = false;
        $programme->event = $event;
        $programme->section = $this->createProgrammeSection($app->getContainer(), $event);
        $programme->roles = [ParticipantRole::Ist, ParticipantRole::TroopLeader, ParticipantRole::TroopParticipant];
        $this->getService($app, ProgrammeRepository::class)->persist($programme);

        return $programme;
    }

    /**
     * @param App<ContainerInterface> $app
     * @return array<mixed>
     */
    private function readParticipants(App $app): array
    {
        $response = $app->handle($this->createApiRequest(self::PATH, self::API_KEY));

        self::assertSame(200, $response->getStatusCode());
        $participants = $this->decodeJson($response)['participants'];
        self::assertIsArray($participants);

        return $participants;
    }
}
