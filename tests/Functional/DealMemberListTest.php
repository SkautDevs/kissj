<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Application\DateTimeUtils;
use kissj\Deal\DealService;
use kissj\Participant\Participant;
use kissj\Participant\TechnicalTeam\TechnicalTeamLeader;
use kissj\Participant\TechnicalTeam\TechnicalTeamLeaderRepository;
use kissj\Participant\TechnicalTeam\TechnicalTeamParticipant;
use kissj\Participant\TechnicalTeam\TechnicalTeamParticipantRepository;
use kissj\User\UserRepository;
use kissj\User\UserStatus;
use LeanMapper\Connection;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class DealMemberListTest extends AppTestCase
{
    public function testTechnicalTeamLeaderSeesEachMembersLinkAndStatus(): void
    {
        $app = $this->getTestApp();
        $this->openNavigamusOffer($app, '+10 days');
        $leader = $this->createTechnicalTeamLeader($app);
        $doneMember = $this->addTechnicalTeamMember($app, $leader, 'Done');
        $missingMember = $this->addTechnicalTeamMember($app, $leader, 'Missing');
        $this->getService($app, DealService::class)->obtainDeal($doneMember, 'sfh');
        $this->getService($app, DealService::class)
            ->markAsDoneByAdmin($this->getFreshParticipant($app, $doneMember), 'sfh');

        $memberList = $this->memberList($this->loadDashboardBody($leader, 'navigamus37'));

        self::assertSame(2, substr_count($memberList, $this->translate($app, 'deal.memberLink')));
        self::assertSame(1, substr_count($memberList, $this->translate($app, 'deal.statusDone')));
        self::assertSame(1, substr_count($memberList, $this->translate($app, 'deal.statusMissing')));
        self::assertSame(2, substr_count($memberList, 'Bezpečný skauting:'));
        preg_match_all('/#token=([a-f0-9]{64})/', $memberList, $matches);
        self::assertCount(2, array_unique($matches[1]));
        self::assertSame(1, $this->countDealRows($app, $doneMember));
        self::assertSame(1, $this->countDealRows($app, $missingMember));
        self::assertSame(
            [$this->fetchToken($app, $doneMember), $this->fetchToken($app, $missingMember)],
            $matches[1],
        );
    }

    public function testTroopLeaderSeesMarksWithoutLinksAndWithoutNewRows(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $this->mutateEventForTest($app->getContainer(), $event, ['endDay' => DateTimeUtils::getDateTime('+10 days')]);
        $leader = $this->createParticipantWithRole($app->getContainer(), 'tl', $event);
        $doneMember = $this->createTroopMember($app, $event, $leader);
        $missingMember = $this->createTroopMember($app, $event, $leader);
        $this->getService($app, DealService::class)->obtainDeal($doneMember, 'sfh');
        $this->getService($app, DealService::class)
            ->markAsDoneByAdmin($this->getFreshParticipant($app, $doneMember), 'sfh');

        $body = $this->loadDashboardBody($leader, 'obrok37');

        $memberList = $this->memberList($body);
        self::assertSame(1, substr_count($memberList, $this->translate($app, 'deal.statusDone')));
        self::assertSame(1, substr_count($memberList, $this->translate($app, 'deal.statusMissing')));
        self::assertStringNotContainsString($this->translate($app, 'deal.memberLink'), $body);
        self::assertSame(1, substr_count($body, '#token='));
        self::assertSame(0, $this->countDealRows($app, $missingMember));
    }

    public function testPatrolLeaderListHasNoMarks(): void
    {
        $app = $this->getTestApp();
        $this->openNavigamusOffer($app, '+10 days');
        $member = $this->createPatrolMemberOnEvent($app, $this->getNavigamusTestEvent($app), 'patrol-member');

        $memberList = $this->memberList($this->loadDashboardBody($member->patrolLeader, 'navigamus37'));

        self::assertStringContainsString('Of Patrol', $memberList);
        self::assertStringNotContainsString($this->translate($app, 'deal.statusDone'), $memberList);
        self::assertStringNotContainsString($this->translate($app, 'deal.statusMissing'), $memberList);
    }

    public function testMemberLinksEndWithTheEventAndWithACancelledRegistration(): void
    {
        $app = $this->getTestApp();
        $this->openNavigamusOffer($app, '+10 days');
        $leader = $this->createTechnicalTeamLeader($app);
        $this->addTechnicalTeamMember($app, $leader, 'Member');

        $memberList = $this->memberList($this->loadDashboardBody($leader, 'navigamus37'));
        self::assertSame(1, substr_count($memberList, '#token='));

        $this->openNavigamusOffer($app, 'yesterday');
        self::assertStringNotContainsString('#token=', $this->loadDashboardBody($leader, 'navigamus37'));

        $this->openNavigamusOffer($app, '+10 days');
        $user = $leader->getUserButNotNull();
        $user->status = UserStatus::Cancelled;
        $this->getService($app, UserRepository::class)->persist($user);
        self::assertStringNotContainsString('#token=', $this->loadDashboardBody($leader, 'navigamus37'));
    }

    public function testLeaderCanDeleteAMemberWhoHasADealRow(): void
    {
        $app = $this->getTestApp();
        $this->openNavigamusOffer($app, '+10 days');
        $leader = $this->createTechnicalTeamLeader($app);
        $member = $this->addTechnicalTeamMember($app, $leader, 'Doomed');
        $this->loadDashboardBody($leader, 'navigamus37');
        self::assertSame(1, $this->countDealRows($app, $member));

        $response = $this->getTestApp(false)->handle($this->createRequest(
            '/v2/event/navigamus37/technical-team/participant/' . $member->id . '/delete',
            'POST',
        ));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame([], $this->getService($app, TechnicalTeamParticipantRepository::class)
            ->findAllForTechnicalTeamLeader($leader));
        self::assertSame(0, $this->countDealRows($app, $member));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function openNavigamusOffer(App $app, string $endDay): void
    {
        $this->mutateEventForTest($app->getContainer(), $this->getNavigamusTestEvent($app), [
            'allowTechnicalTeams' => true,
            'startRegistration' => DateTimeUtils::getDateTime('-1 day'),
            'endDay' => DateTimeUtils::getDateTime($endDay),
        ]);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createTechnicalTeamLeader(App $app): TechnicalTeamLeader
    {
        $participant = $this->createParticipantWithRole(
            $app->getContainer(),
            'ttl',
            $this->getNavigamusTestEvent($app),
        );

        return $this->getService($app, TechnicalTeamLeaderRepository::class)->get($participant->id);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function addTechnicalTeamMember(App $app, TechnicalTeamLeader $leader, string $firstName): Participant
    {
        $member = new TechnicalTeamParticipant();
        $member->technicalTeamLeader = $leader;
        $member->firstName = $firstName;
        $member->lastName = 'Member';
        $this->getService($app, TechnicalTeamParticipantRepository::class)->persist($member);

        return $member;
    }

    private function loadDashboardBody(Participant $participant, string $eventSlug): string
    {
        $_SESSION['user'] = ['id' => $participant->getUserButNotNull()->id];
        session_write_close();

        $response = $this->getTestApp(false)->handle(
            $this->createRequest('/v2/event/' . $eventSlug . '/participant/dashboard')
                ->withHeader('X-Forwarded-Proto', 'https'),
        );

        self::assertSame(200, $response->getStatusCode());

        return (string)$response->getBody();
    }

    private function memberList(string $body): string
    {
        self::assertSame(1, preg_match('/<ol class="text-center">.*?<\/ol>/s', $body, $matches));

        return $matches[0];
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function countDealRows(App $app, Participant $participant): int
    {
        $count = $this->getService($app, Connection::class)
            ->fetchSingle('SELECT COUNT(*) FROM deal WHERE participant_id = %i', $participant->id);
        self::assertIsInt($count);

        return $count;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function fetchToken(App $app, Participant $participant): string
    {
        $token = $this->getService($app, Connection::class)
            ->fetchSingle('SELECT token FROM deal WHERE participant_id = %i', $participant->id);
        self::assertIsString($token);

        return $token;
    }
}
