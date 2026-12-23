<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Application\DateTimeUtils;
use kissj\Authorization\RefusalException;
use kissj\Event\Event;
use kissj\Participant\CancellationPolicy;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRefusal;
use kissj\Participant\ParticipantRole;
use kissj\Participant\ParticipantService;
use kissj\Participant\TechnicalTeam\TechnicalTeamLeaderRepository;
use kissj\Participant\TechnicalTeam\TechnicalTeamParticipant;
use kissj\Participant\TechnicalTeam\TechnicalTeamParticipantRepository;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeEnrolmentRepository;
use kissj\Programme\ProgrammeEnrolmentService;
use kissj\Programme\ProgrammeRepository;
use kissj\User\UserRepository;
use kissj\User\UserStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Tests\AppTestCase;

class CancellationPolicyTest extends AppTestCase
{
    #[DataProvider('cancelCases')]
    public function testCancelRefusal(string $role, ?ParticipantRefusal $refusal): void
    {
        $app = $this->getTestApp();
        $participant = $this->createWithStatus($app, $role, UserStatus::Paid);

        self::assertSame(
            $refusal,
            $this->getService($app, CancellationPolicy::class)->findCancelRefusal($participant),
        );
    }

    /**
     * @return array<string, array{string, ?ParticipantRefusal}>
     */
    public static function cancelCases(): array
    {
        return [
            'ist' => ['ist', null],
            'guest' => ['guest', null],
            'troop leader' => ['tl', null],
            'troop participant' => ['tp', null],
            'patrol leader' => ['pl', ParticipantRefusal::CancelPatrolLeader],
            'patrol participant' => ['pp', ParticipantRefusal::CancelPatrolParticipant],
            'technical team leader' => ['ttl', ParticipantRefusal::CancelTechnicalTeamLeader],
            'technical team participant' => ['ttp', ParticipantRefusal::CancelTechnicalTeamParticipant],
        ];
    }

    #[DataProvider('uncancelCases')]
    public function testUncancelRefusal(string $role, UserStatus $status, ?ParticipantRefusal $refusal): void
    {
        $app = $this->getTestApp();
        $participant = $this->createWithStatus($app, $role, $status);

        self::assertSame(
            $refusal,
            $this->getService($app, CancellationPolicy::class)->findUncancelRefusal($participant),
        );
    }

    /**
     * @return array<string, array{string, UserStatus, ?ParticipantRefusal}>
     */
    public static function uncancelCases(): array
    {
        return [
            'cancelled ist' => ['ist', UserStatus::Cancelled, null],
            'paid ist' => ['ist', UserStatus::Paid, ParticipantRefusal::NotCancelled],
            'cancelled troop leader' => ['tl', UserStatus::Cancelled, null],
            'cancelled patrol leader' => ['pl', UserStatus::Cancelled, ParticipantRefusal::CancelPatrolLeader],
            'cancelled patrol participant' => ['pp', UserStatus::Cancelled, null],
            'paid patrol participant' => ['pp', UserStatus::Paid, ParticipantRefusal::NotCancelled],
            'cancelled technical team leader' => [
                'ttl',
                UserStatus::Cancelled,
                ParticipantRefusal::CancelTechnicalTeamLeader,
            ],
            'cancelled technical team participant' => ['ttp', UserStatus::Cancelled, null],
        ];
    }

    public function testServiceRefusesToUncancelALeader(): void
    {
        $app = $this->getTestApp();
        $leader = $this->createWithStatus($app, 'pl', UserStatus::Cancelled);

        try {
            $this->getService($app, ParticipantService::class)->uncancelParticipant($leader);
            self::fail('A patrol leader must not be uncancelled');
        } catch (RefusalException $exception) {
            self::assertSame(ParticipantRefusal::CancelPatrolLeader, $exception->refusal->reason);
        }

        self::assertSame(
            UserStatus::Cancelled,
            $this->getFreshParticipant($app, $leader)->getUserButNotNull()->status,
        );
    }

    public function testAdminCancelsAPaidParticipantAndFreesTheirProgramme(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $this->openProgrammeEnrolmentWindow($app, $event->slug);
        $participant = $this->createWithStatus($app, 'ist', UserStatus::Paid);
        $programme = $this->createProgramme($app, $event);
        $this->getService($app, ProgrammeEnrolmentService::class)->enrol($participant, $programme->id);
        self::assertSame(1, $this->countEnrolled($app, $programme));

        $response = $this->postAsAdmin($app, $participant, 'admin-cancel-participant');

        $this->assertRedirectedToMend($participant, $response);
        $message = $this->translate($app, 'flash.success.participantCancelled');
        self::assertSame([['type' => 'success', 'message' => $message]], $_SESSION['flashMessages'] ?? null);
        self::assertSame(
            UserStatus::Cancelled,
            $this->getFreshParticipant($app, $participant)->getUserButNotNull()->status,
        );
        self::assertSame(0, $this->countEnrolled($app, $programme));
    }

    public function testAdminUncancelsACancelledParticipant(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createWithStatus($app, 'ist', UserStatus::Cancelled);

        $response = $this->postAsAdmin($app, $participant, 'admin-uncancel-participant');

        $this->assertRedirectedToMend($participant, $response);
        $message = $this->translate($app, 'flash.success.participantUncancelled');
        self::assertSame([['type' => 'success', 'message' => $message]], $_SESSION['flashMessages'] ?? null);
        self::assertSame(
            UserStatus::Paid,
            $this->getFreshParticipant($app, $participant)->getUserButNotNull()->status,
        );
    }

    #[DataProvider('uncancelButtonCases')]
    public function testMendPageOffersUncancelOnlyWhereItWorks(string $role, bool $isOffered): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $participant = $this->createWithStatus($app, $role, UserStatus::Cancelled);
        $path = '/v2/event/' . $event->slug . '/admin/' . $participant->id;

        $response = $this->loginAdminForEvent($app, $event)->handle($this->createRequest($path . '/mend'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($isOffered, str_contains((string)$response->getBody(), $path . '/uncancel'));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function uncancelButtonCases(): array
    {
        return [
            'ist' => ['ist', true],
            'patrol leader' => ['pl', false],
            'patrol participant' => ['pp', true],
            'technical team leader' => ['ttl', false],
        ];
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function postAsAdmin(App $app, Participant $participant, string $routeName): ResponseInterface
    {
        $event = $this->getEvent($app);
        $path = $this->urlFor($app, $routeName, $event, ['participantId' => (string)$participant->id]);

        return $this->loginAdminForEvent($app, $event)->handle($this->createRequest($path, 'POST'));
    }

    private function assertRedirectedToMend(Participant $participant, ResponseInterface $response): void
    {
        self::assertSame(302, $response->getStatusCode());
        self::assertSame(
            '/v2/event/cancellation/admin/' . $participant->id . '/mend',
            $response->getHeaderLine('Location'),
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createProgramme(App $app, Event $event): Programme
    {
        $programme = new Programme();
        $programme->event = $event;
        $programme->section = $this->createProgrammeSection($app->getContainer(), $event);
        $programme->name = 'workshop';
        $programme->description = 'description';
        $programme->start = DateTimeUtils::getDateTime('2099-06-05 08:00');
        $programme->end = DateTimeUtils::getDateTime('2099-06-05 10:00');
        $programme->capacity = 1;
        $programme->isAutoenrolled = false;
        $programme->subcamps = [];
        $programme->roles = [ParticipantRole::Ist];
        $this->getService($app, ProgrammeRepository::class)->persist($programme);

        return $programme;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function countEnrolled(App $app, Programme $programme): int
    {
        return $this->getService($app, ProgrammeEnrolmentRepository::class)->countActiveForProgramme($programme);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function getEvent(App $app): Event
    {
        return $this->getTypedTestEvent($app, 'default', 'cancellation');
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createWithStatus(App $app, string $role, UserStatus $status): Participant
    {
        $event = $this->getEvent($app);
        $participant = match ($role) {
            'pp' => $this->createPatrolMemberOnEvent($app, $event, 'Vlk'),
            'ttp' => $this->createTechnicalTeamMember($app, $event),
            default => $this->createParticipantWithRole($app->getContainer(), $role, $event),
        };
        $user = $participant->getUserButNotNull();
        $user->status = $status;
        $this->getService($app, UserRepository::class)->persist($user);

        return $this->getFreshParticipant($app, $participant);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createTechnicalTeamMember(App $app, Event $event): TechnicalTeamParticipant
    {
        $leader = $this->createParticipantWithRole($app->getContainer(), 'ttl', $event);
        $member = new TechnicalTeamParticipant();
        $member->technicalTeamLeader = $this->getService($app, TechnicalTeamLeaderRepository::class)->get($leader->id);
        $this->getService($app, TechnicalTeamParticipantRepository::class)->persist($member);

        return $member;
    }
}
