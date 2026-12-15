<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\ApiClient\ApiClientType;
use kissj\Deal\DealService;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\TechnicalTeam\TechnicalTeamLeader;
use kissj\Participant\TechnicalTeam\TechnicalTeamParticipant;
use kissj\User\UserRepository;
use kissj\User\UserStatus;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class EntryListSfhRequiredTest extends AppTestCase
{
    private const string ENTRY_KEY = 'test-api-secret-entry-list-sfh';

    public function testRequiredAndDoneAreReportedPerPerson(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'sfh-required-ist');
        $guest = $this->createPaidParticipantOnEvent($app, $event, 'guest');
        $patrolParticipant = $this->createPatrolMemberOnEvent($app, $event, 'sfh-required-pp');
        $patrolLeader = $patrolParticipant->patrolLeader;

        $roles = $this->fetchEntryRoles($app, $event);

        self::assertTrue($roles['ist'][$ist->id]['sfhRequired']);
        self::assertFalse($roles['ist'][$ist->id]['sfh']);
        self::assertFalse($roles['guest'][$guest->id]['sfhRequired']);
        self::assertTrue($roles['pl'][$patrolLeader->id]['sfhRequired']);
        self::assertFalse($this->memberOf($roles['pl'][$patrolLeader->id], $patrolParticipant->id)['sfhRequired']);

        $token = (string)$this->getService($app, DealService::class)->obtainDeal($ist, 'sfh')->token;
        $this->getService($app, DealService::class)->complete($token);

        $rolesAfterCompletion = $this->fetchEntryRoles($app, $event);

        self::assertTrue($rolesAfterCompletion['ist'][$ist->id]['sfh']);
        self::assertTrue($rolesAfterCompletion['ist'][$ist->id]['sfhRequired']);
    }

    public function testNobodyIsRequiredAtAnEventTypeWithoutTheDeal(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $ist = $this->createPaidIstOnEvent($app, $event, 'sfh-required-default');

        $roles = $this->fetchEntryRoles($app, $event);

        self::assertFalse($roles['ist'][$ist->id]['sfhRequired']);
        self::assertFalse($roles['ist'][$ist->id]['sfh']);
    }

    public function testTechnicalTeamMemberIsRequired(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $leader = $this->getFreshParticipant(
            $app,
            $this->createPaidParticipantOnEvent($app, $event, 'ttl'),
        );
        self::assertInstanceOf(TechnicalTeamLeader::class, $leader);
        $member = new TechnicalTeamParticipant();
        $member->technicalTeamLeader = $leader;
        $member->firstName = 'Member';
        $member->lastName = 'Of Team';
        $this->getService($app, ParticipantRepository::class)->persist($member);

        $roles = $this->fetchEntryRoles($app, $event);

        self::assertTrue($roles['ttl'][$leader->id]['sfhRequired']);
        self::assertTrue($this->memberOf($roles['ttl'][$leader->id], $member->id)['sfhRequired']);
    }

    /**
     * @param array<string, mixed> $leader
     * @return array<string, mixed>
     */
    private function memberOf(array $leader, int $memberId): array
    {
        self::assertIsArray($leader['participants']);
        self::assertIsArray($leader['participants'][$memberId]);

        /** @var array<string, mixed> $member */
        $member = $leader['participants'][$memberId];

        return $member;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createPaidParticipantOnEvent(App $app, Event $event, string $role): Participant
    {
        $participant = $this->createParticipantWithRole($app->getContainer(), $role, $event);
        $user = $participant->getUserButNotNull();
        $user->status = UserStatus::Paid;
        $this->getService($app, UserRepository::class)->persist($user);

        return $participant;
    }

    /**
     * @param App<ContainerInterface> $app
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function fetchEntryRoles(App $app, Event $event): array
    {
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Entry, self::ENTRY_KEY);
        $request = $this->createApiRequest('/v3/entry/list', self::ENTRY_KEY)->withQueryParams(['paidOnly' => '1']);

        $response = $app->handle($request);

        self::assertSame(200, $response->getStatusCode());
        /** @var array<string, array<int, array<string, mixed>>> $roles */
        $roles = $this->decodeJson($response)['roles'];

        return $roles;
    }
}
