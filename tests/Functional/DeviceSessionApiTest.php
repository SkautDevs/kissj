<?php

declare(strict_types=1);

namespace Tests\Functional;

use DateTimeImmutable;
use kissj\ApiClient\ApiClientType;
use kissj\Application\DateTimeUtils;
use kissj\Device\DevicePairingRepository;
use kissj\Device\DevicePairingService;
use kissj\Device\DeviceSession;
use kissj\Device\DeviceSessionRepository;
use kissj\Event\Event;
use kissj\Participant\Participant;
use kissj\Participant\Admin\PaymentTransferService;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantRole;
use kissj\Participant\Patrol\PatrolLeader;
use kissj\Participant\Troop\TroopLeader;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentService;
use kissj\Payment\PaymentStatus;
use kissj\Programme\Image\ProgrammeImage;
use kissj\Programme\Image\ProgrammeImageRepository;
use kissj\Programme\Place\ProgrammePlaceService;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeEnrolment;
use kissj\Programme\ProgrammeEnrolmentRepository;
use kissj\Programme\ProgrammeRepository;
use kissj\Programme\ProgrammeSection;
use kissj\User\UserRepository;
use kissj\User\UserStatus;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Slim\App;
use Slim\Exception\HttpException;
use Slim\Psr7\Uri;
use Tests\AppTestCase;

class DeviceSessionApiTest extends AppTestCase
{
    private const string EVENT_SLUG = 'test-event-slug';
    private const string API_KEY = 'device-session-test-key';
    private const string OTHER_EVENT_SLUG = 'device-session-other-event';
    private const string SESSION_HEADER = 'X-Kissj-Device-Session';

    public function testSessionReadReturnsNicknameAndEnrolments(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Session Jana');
        $programme = $this->createProgramme($app, $event, $this->createSection($app, $event, false));
        $token = $this->createSession($app, $participant);
        $this->openProgrammeEnrolmentWindow($app, self::EVENT_SLUG);
        $this->handle($app, '/v3/programme/' . $programme->id . '/enrol', $token, 'POST');

        $response = $this->handle($app, '/v3/programme/participant/session', $token);

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeJson($response);
        self::assertSame(['participant', 'programmes', 'offers', 'orders'], array_keys($body));
        self::assertSame(
            [
                'id' => $participant->id,
                'nickname' => 'Session Jana',
                'role' => 'ist',
                'subcamp' => null,
                'status' => 'paid',
                'personalCode' => null,
                'entryCode' => $participant->entryCode,
                'group' => null,
                'deals' => [],
            ],
            $body['participant'],
        );
        self::assertIsArray($body['programmes']);
        self::assertCount(1, $body['programmes']);
        $listed = $body['programmes'][0];
        self::assertIsArray($listed);
        self::assertSame($programme->id, $listed['id']);
        self::assertSame('session programme', $listed['name']);
    }

    public function testParticipantReadCarriesPlaceIdAndImagesButNoPlaces(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Placed');
        $programme = $this->createProgramme($app, $event, $this->createSection($app, $event, false));
        $place = $this->getService($app, ProgrammePlaceService::class)->findOrCreateByName($event, 'session place');
        $programme->programmePlace = $place;
        $this->getService($app, ProgrammeRepository::class)->persist($programme);
        $filename = str_repeat('c', 32);
        $image = new ProgrammeImage();
        $image->programme = $programme;
        $image->filename = $filename;
        $image->thumbFilename = null;
        $image->alt = 'Ohniště';
        $image->sortOrder = 0;
        $this->getService($app, ProgrammeImageRepository::class)->persist($image);
        $this->enrol($app, $programme, $participant);
        $request = $this->createApiRequest('/v3/programme/participant/session', self::API_KEY)
            ->withUri(new Uri('https', 'kissj.example', 443, '/v3/programme/participant/session'))
            ->withHeader(self::SESSION_HEADER, $this->createSession($app, $participant));

        $response = $app->handle($request);

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeJson($response);
        self::assertFalse(array_key_exists('places', $body));
        self::assertIsArray($body['programmes']);
        self::assertCount(1, $body['programmes']);
        $listed = $body['programmes'][0];
        self::assertIsArray($listed);
        self::assertSame('session place', $listed['place']);
        self::assertSame($place->id, $listed['placeId']);
        self::assertSame([[
            'url' => 'https://kissj.example/v3/programme/image/' . $filename,
            'thumbUrl' => 'https://kissj.example/v3/programme/image/' . $filename . '/thumb',
            'alt' => 'Ohniště',
        ]], $listed['images']);
    }

    public function testSessionReadOrdersProgrammesByStartAndLeavesOutSoftDeletedEnrolments(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $section = $this->createSection($app, $event, false);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Ordered');
        $later = $this->createProgramme($app, $event, $section, start: '2099-06-04 10:00');
        $earlier = $this->createProgramme($app, $event, $section, start: '2099-06-04 08:00');
        $removed = $this->createProgramme($app, $event, $section, start: '2099-06-04 09:00');
        $this->enrol($app, $later, $participant);
        $this->enrol($app, $earlier, $participant);
        $this->getService($app, ProgrammeEnrolmentRepository::class)
            ->softDelete($this->enrol($app, $removed, $participant), DateTimeUtils::getDateTime());
        $token = $this->createSession($app, $participant);

        $response = $this->handle($app, '/v3/programme/participant/session', $token);

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeJson($response);
        self::assertIsArray($body['programmes']);
        self::assertSame([$earlier->id, $later->id], array_column($body['programmes'], 'id'));
        $earlierProgramme = $body['programmes'][0];
        self::assertIsArray($earlierProgramme);
        self::assertSame('2099-06-04T08:00:00+02:00', $earlierProgramme['start']);
        self::assertSame($section->id, $earlierProgramme['sectionId']);
    }

    public function testSessionReadSendsEmptyNicknameAsNull(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $participant = $this->createPaidIstOnEvent($app, $event, '');
        $token = $this->createSession($app, $participant);

        $response = $this->handle($app, '/v3/programme/participant/session', $token);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            [
                'participant' => [
                    'id' => $participant->id,
                    'nickname' => null,
                    'role' => 'ist',
                    'subcamp' => null,
                    'status' => 'paid',
                    'personalCode' => null,
                    'entryCode' => $participant->entryCode,
                    'group' => null,
                    'deals' => [],
                ],
                'programmes' => [],
                'offers' => [],
                'orders' => [],
            ],
            $this->decodeJson($response),
        );
    }

    public function testSessionParticipantCarriesItsRole(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Role Ist');
        $token = $this->createSession($app, $participant);

        $response = $this->handle($app, '/v3/programme/participant/session', $token);

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeJson($response);
        self::assertIsArray($body['participant']);
        self::assertSame('ist', $body['participant']['role']);
        self::assertSame($participant->id, $body['participant']['id']);
        self::assertSame('Role Ist', $body['participant']['nickname']);
    }

    public function testSessionParticipantCarriesTheSubcampOfItsTroopLeader(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, self::API_KEY);
        $leader = $this->createParticipantWithRole($app->getContainer(), 'tl', $event);
        $leader->subcamp = 'orange';
        $this->getService($app, ParticipantRepository::class)->persist($leader);
        $member = $this->createParticipantWithRole($app->getContainer(), 'tp', $event);
        $this->tieToTroop($app, $member, $leader);
        $this->setUserStatus($app, $member, UserStatus::Paid);
        $token = $this->createSession($app, $member);

        $response = $this->handle($app, '/v3/programme/participant/session', $token);

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeJson($response);
        self::assertIsArray($body['participant']);
        self::assertSame('orange', $body['participant']['subcamp']);
    }

    public function testSessionParticipantCarriesItsRegistration(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeObrokEvent($app);
        $leader = $this->createGroupLeader($app, 'tl', $event, 'Stopaři');
        $member = $this->createTroopMember($app, $event, $leader);

        $participant = $this->readSessionParticipant($app, $member);

        self::assertSame(
            ['id', 'nickname', 'role', 'subcamp', 'status', 'personalCode', 'entryCode', 'group', 'deals'],
            array_keys($participant),
        );
        self::assertSame('paid', $participant['status']);
        self::assertSame($member->entryCode, $participant['entryCode']);
        self::assertSame(
            ['kind' => 'troop', 'name' => 'Stopaři', 'leaderName' => $leader->getFullName(), 'leaderPhone' => null],
            $participant['group'],
        );
        self::assertSame('Petr Novák - Bobr', $leader->getFullName());
        $deal = $this->getOnlyDeal($participant);
        self::assertSame(['slug', 'name', 'isDone', 'url'], array_keys($deal));
        self::assertSame('sfh', $deal['slug']);
        self::assertSame('Bezpečný skauting', $deal['name']);
        self::assertFalse($deal['isDone']);
        self::assertIsString($deal['url']);
        self::assertMatchesRegularExpression(
            '~^https://skautdevs\.github\.io/sfh-velke-akce/obrok/#token=[a-f0-9]{64}&api=.+$~',
            $deal['url'],
        );
    }

    public function testSecretsOfTheSessionReadAreNotLogged(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeObrokEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Paid);

        $participant = $this->readSessionParticipant($app, $leader);

        self::assertSame($leader->tieCode, $participant['personalCode']);
        $url = $this->getOnlyDeal($participant)['url'];
        self::assertIsString($url);
        self::assertSame(1, preg_match('~#token=([a-f0-9]{64})~', $url, $matches));
        $logged = json_encode($this->getTestLogHandler()->getRecords(), JSON_THROW_ON_ERROR);
        foreach ([$leader->tieCode, $leader->entryCode, $matches[1]] as $secret) {
            self::assertStringNotContainsString($secret, $logged);
        }
    }

    #[DataProvider('unpaidStatuses')]
    public function testEntryCodeIsSentOnlyToAPaidParticipant(UserStatus $status): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, $status);

        $participant = $this->readSessionParticipant($app, $ist);

        self::assertSame($status->value, $participant['status']);
        self::assertNull($participant['entryCode']);
    }

    /**
     * @return array<string, array{UserStatus}>
     */
    public static function unpaidStatuses(): array
    {
        return [
            'open' => [UserStatus::Open],
            'closed' => [UserStatus::Closed],
            'approved' => [UserStatus::Approved],
        ];
    }

    public function testEntryCodeIsNotSentWhereTheEventTypeDoesNotMailIt(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTypedTestEvent($app, 'korbo', 'device-session-korbo');
        self::assertFalse($event->getEventType()->showParticipantInfoInMail());
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, self::API_KEY);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);

        $participant = $this->readSessionParticipant($app, $ist);

        self::assertSame('paid', $participant['status']);
        self::assertNull($participant['entryCode']);
    }

    public function testPersonalCodeIsSentWhenTheDashboardShowsIt(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeObrokEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Open);
        $member = $this->createTroopMember($app, $event, $leader);

        self::assertSame($leader->tieCode, $this->readSessionParticipant($app, $leader)['personalCode']);
        self::assertNull($this->readSessionParticipant($app, $member)['personalCode']);
    }

    public function testPersonalCodeIsNotSentToAMemberWithoutADashboard(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeObrokEvent($app);
        $member = $this->createPatrolMemberOnEvent($app, $event, 'Vlk');
        $this->setUserStatus($app, $member, UserStatus::Approved);

        $participant = $this->readSessionParticipant($app, $member);

        self::assertSame('approved', $participant['status']);
        self::assertNull($participant['personalCode']);
    }

    #[DataProvider('groupLeaders')]
    public function testALeaderHasItsOwnGroupWithoutALeaderName(string $role, string $kind): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeObrokEvent($app);
        $leader = $this->createGroupLeader($app, $role, $event, 'Stopaři');
        $this->setTelephoneNumber($app, $leader, '+420777123456');

        self::assertSame(
            ['kind' => $kind, 'name' => 'Stopaři', 'leaderName' => null, 'leaderPhone' => null],
            $this->readSessionParticipant($app, $leader)['group'],
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function groupLeaders(): array
    {
        return [
            'troop leader' => ['tl', 'troop'],
            'patrol leader' => ['pl', 'patrol'],
        ];
    }

    public function testAnIstHasNoGroup(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeObrokEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'Alone');

        self::assertNull($this->readSessionParticipant($app, $ist)['group']);
    }

    public function testAnUntiedTroopMemberHasNoGroup(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeObrokEvent($app);
        $member = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Open);

        self::assertNull($this->readSessionParticipant($app, $member)['group']);
    }

    #[DataProvider('missingGroupNames')]
    public function testAGroupWithoutANameIsNoGroup(?string $groupName): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeObrokEvent($app);
        $leader = $this->createGroupLeader($app, 'tl', $event, $groupName);
        $member = $this->createTroopMember($app, $event, $leader);

        self::assertNull($this->readSessionParticipant($app, $leader)['group']);
        self::assertNull($this->readSessionParticipant($app, $member)['group']);
    }

    /**
     * @return array<string, array{?string}>
     */
    public static function missingGroupNames(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'blank' => [' '],
        ];
    }

    public function testAFinishedDealIsDone(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeObrokEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'Trained');
        $this->finishTraining($app, $ist);

        self::assertTrue($this->getOnlyDeal($this->readSessionParticipant($app, $ist))['isDone']);
    }

    public function testARoleWithoutDealsHasNone(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeObrokEvent($app);
        $guest = $this->createParticipantWithStatus($app, 'guest', $event, UserStatus::Paid);

        self::assertSame([], $this->readSessionParticipant($app, $guest)['deals']);
    }

    public function testDealNamesComeInTheLanguageTheRequestAsksFor(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeObrokEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'English');

        self::assertSame('Safe From Harm', $this->getOnlyDeal($this->readSessionParticipant($app, $ist, 'en'))['name']);
        self::assertSame(
            'Bezpečný skauting',
            $this->getOnlyDeal($this->readSessionParticipant($app, $ist, 'cs'))['name'],
        );
    }

    public function testPatrolMemberReadsItsLeadersStatus(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeObrokEvent($app);
        $member = $this->createPatrolMemberOnEvent($app, $event, 'Vlk');
        $leader = $this->createGroupLeader($app, 'pl', $event, 'Lišky');
        $this->tieToPatrol($app, $member, $leader);
        $leaderUser = $leader->getUserButNotNull();
        $leaderUser->status = UserStatus::Closed;
        $this->getService($app, UserRepository::class)->persist($leaderUser);

        $participant = $this->readSessionParticipant($app, $member);

        self::assertSame('closed', $participant['status']);
        self::assertSame(
            ['kind' => 'patrol', 'name' => 'Lišky', 'leaderName' => 'Petr Novák - Bobr', 'leaderPhone' => null],
            $participant['group'],
        );
    }

    public function testALeaderWithoutANameHasNoLeaderName(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeObrokEvent($app);
        $leader = $this->createGroupLeader($app, 'tl', $event, 'Stopaři');
        $leader->firstName = null;
        $leader->lastName = null;
        $leader->nickname = null;
        $this->getService($app, ParticipantRepository::class)->persist($leader);
        $member = $this->createTroopMember($app, $event, $leader);

        self::assertSame(
            ['kind' => 'troop', 'name' => 'Stopaři', 'leaderName' => null, 'leaderPhone' => null],
            $this->readSessionParticipant($app, $member)['group'],
        );
    }

    public function testAMemberGetsThePhoneOfItsLeader(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeObrokEvent($app);
        $leader = $this->createGroupLeader($app, 'tl', $event, 'Stopaři');
        $this->setTelephoneNumber($app, $leader, '+420777123456');
        $member = $this->createTroopMember($app, $event, $leader);

        $group = $this->readSessionParticipant($app, $member)['group'];

        self::assertIsArray($group);
        self::assertSame('+420777123456', $group['leaderPhone']);
    }

    public function testALeaderWithoutAPhoneGivesNoLeaderPhone(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeObrokEvent($app);
        $leader = $this->createGroupLeader($app, 'tl', $event, 'Stopaři');
        $this->setTelephoneNumber($app, $leader, null);
        $member = $this->createTroopMember($app, $event, $leader);

        $group = $this->readSessionParticipant($app, $member)['group'];

        self::assertIsArray($group);
        self::assertArrayHasKey('leaderPhone', $group);
        self::assertNull($group['leaderPhone']);
    }

    public function testSessionReadQueryCountDoesNotGrowWithEnrolments(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $sections = [$this->createSection($app, $event, false), $this->createSection($app, $event, false)];
        $participant = $this->createPaidIstOnEvent($app, $event, 'Counted');
        $token = $this->createSession($app, $participant);
        $queryCounter = $this->attachQueryCounter($app);
        $request = $this->createApiRequest('/v3/programme/participant/session', self::API_KEY)
            ->withHeader(self::SESSION_HEADER, $token);

        foreach ([0, 1] as $index) {
            $this->enrol(
                $app,
                $this->createProgramme($app, $event, $sections[$index], start: '2099-06-07 08:00'),
                $participant,
            );
        }
        $queriesWithTwoEnrolments = $this->countQueriesOf($app, $queryCounter, $request);

        foreach ([2, 3, 4] as $index) {
            $this->enrol(
                $app,
                $this->createProgramme($app, $event, $sections[$index % 2], start: '2099-06-07 09:00'),
                $participant,
            );
        }
        $queriesWithFiveEnrolments = $this->countQueriesOf($app, $queryCounter, $request);

        $response = $app->handle($request);
        self::assertSame(200, $response->getStatusCode());
        $programmes = $this->decodeJson($response)['programmes'];
        self::assertIsArray($programmes);
        self::assertCount(5, $programmes);
        self::assertSame($queriesWithTwoEnrolments, $queriesWithFiveEnrolments);
    }

    public function testSessionOfTransferSenderStaysValidWithNoProgrammes(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $this->openProgrammeEnrolmentWindow($app, self::EVENT_SLUG);
        $paymentService = $this->getService($app, PaymentService::class);
        $sender = $this->createPaidIstOnEvent($app, $event, 'Sender');
        $payment = $paymentService->createAndPersistNewEventPayment($sender);
        $payment->status = PaymentStatus::Paid;
        $this->getService($app, PaymentRepository::class)->persist($payment);
        $recipient = $this->createPaidIstOnEvent($app, $event, 'Recipient');
        $this->setUserStatus($app, $recipient, UserStatus::Approved);
        $programme = $this->createProgramme($app, $event, $this->createSection($app, $event, false));
        $token = $this->createSession($app, $sender);
        self::assertSame(
            200,
            $this->handle($app, '/v3/programme/' . $programme->id . '/enrol', $token, 'POST')->getStatusCode(),
        );

        $this->initializeMailerSettings($app, $event);
        $this->captureSentMessageRecipients($app);
        $participantRepository = $this->getService($app, ParticipantRepository::class);
        $this->getService($app, PaymentTransferService::class)->transferPayment(
            $participantRepository->getParticipantFromUser($sender->getUserButNotNull()),
            $participantRepository->getParticipantFromUser($recipient->getUserButNotNull()),
        );

        $response = $this->handle($this->getTestApp(false), '/v3/programme/participant/session', $token);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->decodeJson($response)['programmes']);
    }

    public function testMissingUnknownAndExpiredSessionIs401(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Expired');
        $expired = $this->createSession($app, $participant, DateTimeUtils::getDateTime('-1 minute'));

        $missing = $app->handle($this->createApiRequest('/v3/programme/participant/session', self::API_KEY));
        $empty = $this->handle($app, '/v3/programme/participant/session', '');
        $unknown = $this->handle($app, '/v3/programme/participant/session', bin2hex(random_bytes(32)));
        $expiredResponse = $this->handle($app, '/v3/programme/participant/session', $expired);

        foreach ([$missing, $empty, $unknown, $expiredResponse] as $response) {
            self::assertSame(401, $response->getStatusCode());
            self::assertSame('', (string)$response->getBody());
        }
    }

    public function testCancelledParticipantSessionIs401(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Cancelled');
        $token = $this->createSession($app, $participant);
        $this->setUserStatus($app, $participant, UserStatus::Cancelled);

        $response = $this->handle($app, '/v3/programme/participant/session', $token);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('', (string)$response->getBody());
    }

    public function testSessionOfEventWithEndedEventClientIs401(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Ended client');
        $token = $this->createSession($app, $participant);
        $this->createApiClientForTest(
            $app->getContainer(),
            $event,
            ApiClientType::Event,
            self::API_KEY,
            DateTimeUtils::getDateTime('-1 minute'),
        );

        $response = $this->handle($app, '/v3/programme/participant/session', $token);

        self::assertSame(401, $response->getStatusCode());
        self::assertFalse(
            $this->getService($app, DevicePairingService::class)->isDeviceAccessAllowed(
                $participant->getUserButNotNull(),
            ),
        );
    }

    public function testSessionOfAnotherEventIs401(): void
    {
        $app = $this->getTestApp();
        $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $otherEvent = $this->getTypedTestEvent($app, 'default', self::OTHER_EVENT_SLUG);
        $participant = $this->createPaidIstOnEvent($app, $otherEvent, 'Foreign');
        $expiresAt = DateTimeUtils::getDateTime('+1 month');
        $token = $this->createSession($app, $participant, $expiresAt);

        $response = $this->handle($app, '/v3/programme/participant/session', $token);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('', (string)$response->getBody());
        self::assertSame($expiresAt->getTimestamp(), $this->findSession($app, $token)->expiresAt->getTimestamp());
    }

    public function testSessionIsExtendedOnlyWhenMoreThanADayShort(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Extended');
        $dueToken = $this->createSession($app, $participant, DateTimeUtils::getDateTime('+5 months'));
        $freshExpiry = DateTimeUtils::getDateTime('+6 months -1 hour');
        $freshToken = $this->createSession($app, $participant, $freshExpiry);

        self::assertSame(200, $this->handle($app, '/v3/programme/participant/session', $dueToken)->getStatusCode());
        self::assertSame(200, $this->handle($app, '/v3/programme/participant/session', $freshToken)->getStatusCode());

        self::assertEqualsWithDelta(
            DateTimeUtils::getDateTime('+6 months')->getTimestamp(),
            $this->findSession($app, $dueToken)->expiresAt->getTimestamp(),
            60,
        );
        self::assertSame(
            $freshExpiry->getTimestamp(),
            $this->findSession($app, $freshToken)->expiresAt->getTimestamp(),
        );
    }

    public function testEnrolAndWithdrawOk(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $this->openProgrammeEnrolmentWindow($app, self::EVENT_SLUG);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Enrols');
        $programme = $this->createProgramme($app, $event, $this->createSection($app, $event, false));
        $token = $this->createSession($app, $participant);
        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);

        $enrol = $this->handle($app, '/v3/programme/' . $programme->id . '/enrol', $token, 'POST');

        self::assertSame(200, $enrol->getStatusCode());
        self::assertSame('application/json', $enrol->getHeaderLine('Content-Type'));
        self::assertSame('{"ok":true}', (string)$enrol->getBody());
        self::assertNotNull($enrolmentRepository->findActive($programme, $participant));

        $withdraw = $this->handle($app, '/v3/programme/' . $programme->id . '/withdraw', $token, 'POST');

        self::assertSame(200, $withdraw->getStatusCode());
        self::assertSame('{"ok":true}', (string)$withdraw->getBody());
        self::assertNull($enrolmentRepository->findActive($programme, $participant));
    }

    public function testOldRegisterPathsAreGone(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $this->openProgrammeEnrolmentWindow($app, self::EVENT_SLUG);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Old Paths');
        $programme = $this->createProgramme($app, $event, $this->createSection($app, $event, false));
        $token = $this->createSession($app, $participant);

        foreach (['register', 'unregister'] as $oldAction) {
            try {
                $this->handle($app, '/v3/programme/' . $programme->id . '/' . $oldAction, $token, 'POST');
                self::fail($oldAction . ' route still exists');
            } catch (HttpException $exception) {
                self::assertContains($exception->getCode(), [404, 405], $oldAction);
            }
        }
    }

    public function testOldDevicePathsAreGone(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $token = $this->createSession($app, $this->createPaidIstOnEvent($app, $event, 'Old Device Paths'));
        $bodies = [
            'pairing/start' => ['deviceId' => bin2hex(random_bytes(32))],
            'pairing/poll' => ['deviceCode' => $this->createDevicePairing($app, $event)->deviceCode],
            'session/revoke' => [],
        ];

        foreach ($bodies as $oldPath => $body) {
            $request = $this->createApiRequest('/v3/programme/' . $oldPath, self::API_KEY, 'POST')
                ->withHeader(self::SESSION_HEADER, $token);
            $request->getBody()->write(json_encode($body, JSON_THROW_ON_ERROR));
            try {
                $app->handle($request);
                self::fail($oldPath . ' route still exists');
            } catch (HttpException $exception) {
                self::assertContains($exception->getCode(), [404, 405], $oldPath);
            }
        }
    }

    public function testEveryErrorCode(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Errors');
        $token = $this->createSession($app, $participant);
        $section = $this->createSection($app, $event, true);
        $plain = $this->createProgramme($app, $event, $section);

        $this->assertError(
            $app,
            'closed',
            'flash.warning.programmeEnrolmentClosed',
            '/v3/programme/' . $plain->id . '/enrol',
            $token,
        );
        $this->assertError(
            $app,
            'closed',
            'flash.warning.programmeEnrolmentClosed',
            '/v3/programme/' . $plain->id . '/withdraw',
            $token,
        );

        $this->openProgrammeEnrolmentWindow($app, self::EVENT_SLUG);
        $autoenrolled = $this->createProgramme($app, $event, $section, autoenrolled: true);
        $started = $this->createProgramme($app, $event, $section, start: '-1 hour');
        $this->enrol($app, $started, $participant);
        $guestOnly = $this->createProgramme($app, $event, $section, roles: [ParticipantRole::Guest]);
        $greenOnly = $this->createProgramme($app, $event, $section, subcamps: ['green']);
        $deleted = $this->createProgramme($app, $event, $section);
        $deleted->deletedAt = DateTimeUtils::getDateTime();
        $this->getService($app, ProgrammeRepository::class)->persist($deleted);
        $otherEvent = $this->getTypedTestEvent($app, 'default', self::OTHER_EVENT_SLUG);
        $foreign = $this->createProgramme($app, $otherEvent, $this->createSection($app, $otherEvent, false));

        $this->assertError($app, 'notFound', 'flash.error.programmeNotFound', '/v3/programme/99999999/enrol', $token);
        $this->assertError(
            $app,
            'notFound',
            'flash.error.programmeNotFound',
            '/v3/programme/99999999/withdraw',
            $token,
        );
        $this->assertError(
            $app,
            'notFound',
            'flash.error.programmeNotFound',
            '/v3/programme/' . $foreign->id . '/enrol',
            $token,
        );
        $this->assertError(
            $app,
            'notFound',
            'flash.error.programmeNotFound',
            '/v3/programme/' . $deleted->id . '/enrol',
            $token,
        );
        $this->assertError(
            $app,
            'notFound',
            'flash.error.programmeNotFound',
            '/v3/programme/' . $deleted->id . '/withdraw',
            $token,
        );
        $this->assertError(
            $app,
            'notPossible',
            'flash.warning.programmeNotPossible',
            '/v3/programme/' . $autoenrolled->id . '/enrol',
            $token,
        );
        $this->assertError(
            $app,
            'notPossible',
            'flash.warning.programmeNotPossible',
            '/v3/programme/' . $autoenrolled->id . '/withdraw',
            $token,
        );
        $this->assertError(
            $app,
            'started',
            'flash.warning.programmeStarted',
            '/v3/programme/' . $started->id . '/enrol',
            $token,
        );
        $this->assertError(
            $app,
            'started',
            'flash.warning.programmeStarted',
            '/v3/programme/' . $started->id . '/withdraw',
            $token,
        );
        $this->assertError(
            $app,
            'wrongRole',
            'flash.warning.programmeWrongRole',
            '/v3/programme/' . $guestOnly->id . '/enrol',
            $token,
        );
        $this->assertError(
            $app,
            'wrongSubcamp',
            'flash.warning.programmeWrongSubcamp',
            '/v3/programme/' . $greenOnly->id . '/enrol',
            $token,
        );
        $this->assertError(
            $app,
            'notEnrolled',
            'flash.warning.programmeNotEnrolled',
            '/v3/programme/' . $plain->id . '/withdraw',
            $token,
        );

        self::assertSame(
            200,
            $this->handle($app, '/v3/programme/' . $plain->id . '/enrol', $token, 'POST')->getStatusCode(),
        );
        $this->assertError(
            $app,
            'alreadyEnrolled',
            'flash.warning.programmeAlreadyEnrolled',
            '/v3/programme/' . $plain->id . '/enrol',
            $token,
        );

        $overlapping = $this->createProgramme($app, $event, $section);
        $this->assertError(
            $app,
            'conflict',
            'flash.warning.programmeConflict',
            '/v3/programme/' . $overlapping->id . '/enrol',
            $token,
        );

        $otherSection = $this->createSection($app, $event, false);
        $capped = $this->createProgramme($app, $event, $otherSection, capacity: 1, start: '2099-06-03 12:00');
        $other = $this->createPaidIstOnEvent($app, $event, 'Takes the spot');
        $otherToken = $this->createSession($app, $other);
        self::assertSame(
            200,
            $this->handle($app, '/v3/programme/' . $capped->id . '/enrol', $otherToken, 'POST')->getStatusCode(),
        );
        $this->assertError(
            $app,
            'full',
            'flash.warning.programmeFull',
            '/v3/programme/' . $capped->id . '/enrol',
            $token,
        );

        $this->setUserStatus($app, $participant, UserStatus::Open);
        $this->mutateEventForTest($app->getContainer(), $event, [
            'programmeEnrolmentStart' => DateTimeUtils::getDateTime('-2 hours'),
            'programmeEnrolmentEnd' => DateTimeUtils::getDateTime('-1 hour'),
        ]);
        $this->assertError(
            $app,
            'notPaid',
            'flash.warning.programmeNotPaid',
            '/v3/programme/' . $capped->id . '/enrol',
            $token,
        );
        $this->openProgrammeEnrolmentWindow($app, self::EVENT_SLUG);
        $this->assertError(
            $app,
            'notPaid',
            'flash.warning.programmeNotPaid',
            '/v3/programme/' . $capped->id . '/enrol',
            $token,
        );
        $this->assertError(
            $app,
            'notPaid',
            'flash.warning.programmeNotPaid',
            '/v3/programme/' . $plain->id . '/withdraw',
            $token,
        );
    }

    public function testAnOpenProgrammeIsAddedAndRemovedWithoutAnEnrolmentWindow(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $open = $this->createProgramme($app, $event, $this->createSection($app, $event, false), capacity: null);
        $token = $this->createSession($app, $this->createPaidIstOnEvent($app, $event, 'Just comes'));

        $enrolled = $this->handle($app, '/v3/programme/' . $open->id . '/enrol', $token, 'POST');

        self::assertSame(200, $enrolled->getStatusCode());
        $held = $this->decodeJson($this->handle($app, '/v3/programme/participant/session', $token));
        self::assertIsArray($held['programmes']);
        self::assertSame([$open->id], array_column($held['programmes'], 'id'));

        $withdrawn = $this->handle($app, '/v3/programme/' . $open->id . '/withdraw', $token, 'POST');

        self::assertSame(200, $withdrawn->getStatusCode());
        $left = $this->decodeJson($this->handle($app, '/v3/programme/participant/session', $token));
        self::assertSame([], $left['programmes']);
    }

    public function testRefusalMessageComesInTheLanguageTheRequestAsksFor(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, self::API_KEY);
        $this->openProgrammeEnrolmentWindow($app, $event->slug);
        $capped = $this->createProgramme($app, $event, $this->createSection($app, $event, false), capacity: 1);
        $this->enrol($app, $capped, $this->createPaidIstOnEvent($app, $event, 'Takes the spot'));
        $token = $this->createSession($app, $this->createPaidIstOnEvent($app, $event, 'Comes late'));
        $request = $this->createApiRequest('/v3/programme/' . $capped->id . '/enrol', self::API_KEY, 'POST')
            ->withHeader(self::SESSION_HEADER, $token)
            ->withHeader('Accept-Language', 'en');

        $response = $app->handle($request);

        self::assertSame(
            ['error' => 'full', 'message' => 'This programme is full.'],
            $this->decodeJson($response),
        );
    }

    public function testRefusedEnrolAnswersCodeAndMessage(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $this->openProgrammeEnrolmentWindow($app, self::EVENT_SLUG);
        $capped = $this->createProgramme($app, $event, $this->createSection($app, $event, false), capacity: 1);
        $this->enrol($app, $capped, $this->createPaidIstOnEvent($app, $event, 'Takes the spot'));
        $token = $this->createSession($app, $this->createPaidIstOnEvent($app, $event, 'Comes late'));
        $path = '/v3/programme/' . $capped->id . '/enrol';

        $response = $this->handle($app, $path, $token, 'POST');

        self::assertSame(400, $response->getStatusCode());
        self::assertSame(
            ['error' => 'full', 'message' => $this->translate($app, 'flash.warning.programmeFull')],
            $this->decodeJson($response),
        );
    }

    public function testWriteWithoutSessionIs401BeforeAnyCode(): void
    {
        $app = $this->getTestApp();
        $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);

        $response = $app->handle($this->createApiRequest('/v3/programme/1/enrol', self::API_KEY, 'POST'));

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('', (string)$response->getBody());
    }

    public function testSwapOk(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $this->openProgrammeEnrolmentWindow($app, self::EVENT_SLUG);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Swaps');
        $section = $this->createSection($app, $event, true);
        $held = $this->createProgramme($app, $event, $section);
        $target = $this->createProgramme($app, $event, $section);
        $this->enrol($app, $held, $participant);
        $token = $this->createSession($app, $participant);

        $swap = $this->swap($app, $target->id, $token, '{"withdrawFrom":[' . $held->id . ']}');

        self::assertSame(200, $swap->getStatusCode());
        self::assertSame('application/json', $swap->getHeaderLine('Content-Type'));
        self::assertSame('{"ok":true}', (string)$swap->getBody());
        $programmes = $this->decodeJson(
            $this->handle($app, '/v3/programme/participant/session', $token),
        )['programmes'];
        self::assertIsArray($programmes);
        self::assertSame([$target->id], array_column($programmes, 'id'));
    }

    #[DataProvider('malformedSwapBodies')]
    public function testSwapWithAMalformedBodyIs400(string $body, UserStatus $status = UserStatus::Paid): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $this->openProgrammeEnrolmentWindow($app, self::EVENT_SLUG);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Malformed');
        $this->setUserStatus($app, $participant, $status);
        $token = $this->createSession($app, $participant);

        $response = $this->swap($app, 99999999, $token, $body);

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('text/plain', $response->getHeaderLine('Content-Type'));
        self::assertSame('Invalid withdrawFrom', (string)$response->getBody());
    }

    /**
     * @return array<string, array{0: string, 1?: UserStatus}>
     */
    public static function malformedSwapBodies(): array
    {
        return [
            'no body' => [''],
            'no JSON' => ['{"withdrawFrom":'],
            'a body that is no object' => ['[12]'],
            'no withdrawFrom' => ['{}'],
            'null' => ['{"withdrawFrom":null}'],
            'an empty list' => ['{"withdrawFrom":[]}'],
            'a list with a string' => ['{"withdrawFrom":["a"]}'],
            'a numeric string' => ['{"withdrawFrom":["12"]}'],
            'a fraction' => ['{"withdrawFrom":[1.5]}'],
            'zero' => ['{"withdrawFrom":[0]}'],
            'a negative number' => ['{"withdrawFrom":[-1]}'],
            'a repeated number' => ['{"withdrawFrom":[3,3]}'],
            'eleven ids' => ['{"withdrawFrom":[1,2,3,4,5,6,7,8,9,10,11]}'],
            'a string' => ['{"withdrawFrom":"12"}'],
            'an object' => ['{"withdrawFrom":{"id":12}}'],
            'an object with list keys' => ['{"withdrawFrom":{"0":12}}'],
            'an unpaid participant' => ['{}', UserStatus::Open],
        ];
    }

    public function testSwapAcceptsTenIds(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $this->openProgrammeEnrolmentWindow($app, self::EVENT_SLUG);
        $token = $this->createSession($app, $this->createPaidIstOnEvent($app, $event, 'Lists ten'));

        $response = $this->swap($app, 99999999, $token, '{"withdrawFrom":[1,2,3,4,5,6,7,8,9,10]}');

        self::assertSame('notFound', $this->decodeJson($response)['error']);
    }

    public function testSwapWithoutSessionIs401BeforeAnyCode(): void
    {
        $app = $this->getTestApp();
        $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);

        $response = $app->handle($this->createApiRequest('/v3/programme/1/swap', self::API_KEY, 'POST'));

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('', (string)$response->getBody());
    }

    public function testEverySwapErrorCode(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Swap errors');
        $token = $this->createSession($app, $participant);
        $section = $this->createSection($app, $event, true);
        $held = $this->createProgramme($app, $event, $section);
        $this->enrol($app, $held, $participant);
        $alsoHeld = $this->createProgramme($app, $event, $section, start: '2099-06-03 11:00');
        $this->enrol($app, $alsoHeld, $participant);
        $autoenrolled = $this->createProgramme($app, $event, $section, autoenrolled: true);
        $started = $this->createProgramme($app, $event, $section, start: '-1 hour');
        $this->enrol($app, $started, $participant);
        $guestOnly = $this->createProgramme($app, $event, $section, roles: [ParticipantRole::Guest]);
        $greenOnly = $this->createProgramme($app, $event, $section, subcamps: ['green']);
        $full = $this->createProgramme($app, $event, $section, capacity: 0, start: '2099-06-03 09:00');
        $otherEvent = $this->getTypedTestEvent($app, 'default', self::OTHER_EVENT_SLUG);
        $foreign = $this->createProgramme($app, $otherEvent, $this->createSection($app, $otherEvent, false));

        $this->setUserStatus($app, $participant, UserStatus::Open);
        $this->assertSwapError($app, 'notPaid', 'flash.warning.programmeNotPaid', $full, [$held->id], $token);
        $this->setUserStatus($app, $participant, UserStatus::Paid);
        $this->assertSwapError($app, 'closed', 'flash.warning.programmeEnrolmentClosed', $full, [$held->id], $token);
        $this->openProgrammeEnrolmentWindow($app, self::EVENT_SLUG);

        $notFound = 'flash.error.programmeNotFound';
        $notPossible = 'flash.warning.programmeNotPossible';
        $startedKey = 'flash.warning.programmeStarted';
        $notListed = [99999999];
        $this->assertSwapError($app, 'notFound', $notFound, $foreign, $notListed, $token);
        $this->assertSwapError($app, 'notPossible', $notPossible, $autoenrolled, $notListed, $token);
        $this->assertSwapError($app, 'started', $startedKey, $started, $notListed, $token);
        $this->assertSwapError($app, 'wrongRole', 'flash.warning.programmeWrongRole', $guestOnly, $notListed, $token);
        $this->assertSwapError(
            $app,
            'wrongSubcamp',
            'flash.warning.programmeWrongSubcamp',
            $greenOnly,
            $notListed,
            $token,
        );
        $this->assertSwapError(
            $app,
            'alreadyEnrolled',
            'flash.warning.programmeAlreadyEnrolled',
            $held,
            $notListed,
            $token,
        );

        $this->assertSwapError($app, 'notFound', $notFound, $full, [$foreign->id], $token);
        $this->assertSwapError($app, 'notPossible', $notPossible, $full, [$autoenrolled->id], $token);
        $this->assertSwapError($app, 'started', $startedKey, $full, [$started->id], $token);
        $this->assertSwapError(
            $app,
            'notEnrolled',
            'flash.warning.programmeNotEnrolled',
            $full,
            [$guestOnly->id],
            $token,
        );

        $this->assertSwapError($app, 'conflict', 'flash.warning.programmeConflict', $full, [$alsoHeld->id], $token);
        $this->assertSwapError($app, 'full', 'flash.warning.programmeFull', $full, [$held->id], $token);

        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);
        foreach ([$held, $alsoHeld, $started] as $kept) {
            self::assertNotNull($enrolmentRepository->findActive($kept, $participant));
        }
    }

    public function testRevokeDeletesTheSession(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Revoked');
        $token = $this->createSession($app, $participant);
        $otherDeviceToken = $this->createSession($app, $participant);
        $otherParticipantToken = $this->createSession($app, $this->createPaidIstOnEvent($app, $event, 'Untouched'));

        $response = $this->handle($app, '/v3/device/session/revoke', $token, 'POST');

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['ok' => true], $this->decodeJson($response));
        foreach (
            [
                $this->handle($app, '/v3/programme/participant/session', $token),
                $this->handle($app, '/v3/device/session/revoke', $token, 'POST'),
            ] as $afterRevoke
        ) {
            self::assertSame(401, $afterRevoke->getStatusCode());
            self::assertSame('', (string)$afterRevoke->getBody());
        }
        foreach ([$otherDeviceToken, $otherParticipantToken] as $untouchedToken) {
            self::assertSame(
                200,
                $this->handle($app, '/v3/programme/participant/session', $untouchedToken)->getStatusCode(),
            );
        }
    }

    public function testRevokedSessionIsNotReissuedByItsPairing(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Reissue');
        $pairing = $this->createDevicePairing($app, $event);
        $this->getService($app, DevicePairingService::class)->approveEnteredCode(
            $pairing->userCode,
            $pairing->event,
            $participant,
        );
        $approved = $this->decodeJson($this->poll($app, $pairing->deviceCode));
        self::assertSame('approved', $approved['status']);
        $token = $approved['sessionToken'];
        self::assertIsString($token);

        self::assertSame(200, $this->handle($app, '/v3/device/session/revoke', $token, 'POST')->getStatusCode());
        $pairingRepository = $this->getService($app, DevicePairingRepository::class);
        $stored = $pairingRepository->get($pairing->id);
        $stored->lastPolledAt = DateTimeUtils::getDateTime('-6 seconds');
        $pairingRepository->persist($stored);
        $late = $this->poll($app, $pairing->deviceCode);

        self::assertSame('{"status":"expired"}', (string)$late->getBody());
        self::assertCount(
            0,
            $this->getService($app, DeviceSessionRepository::class)->findBy(['participant' => $participant]),
        );
    }

    public function testPatrolMemberSessionReadsTheMembersProgrammes(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $member = $this->createPatrolMemberOnEvent($app, $event, 'Vlk');
        $programme = $this->createProgramme($app, $event, $this->createSection($app, $event, false));
        $this->enrol($app, $programme, $member);
        $token = $this->createSession($app, $member);

        $response = $this->handle($app, '/v3/programme/participant/session', $token);

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeJson($response);
        self::assertSame(
            [
                'id' => $member->id,
                'nickname' => 'Vlk',
                'role' => 'pp',
                'subcamp' => null,
                'status' => 'paid',
                'personalCode' => null,
                'entryCode' => $member->entryCode,
                'group' => null,
                'deals' => [],
            ],
            $body['participant'],
        );
        self::assertIsArray($body['programmes']);
        self::assertSame([$programme->id], array_column($body['programmes'], 'id'));
    }

    public function testPatrolMemberSessionOfCancelledLeaderIs401(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $member = $this->createPatrolMemberOnEvent($app, $event, 'Liška');
        $token = $this->createSession($app, $member);
        $this->setUserStatus($app, $member, UserStatus::Cancelled);

        $response = $this->handle($app, '/v3/programme/participant/session', $token);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('', (string)$response->getBody());
    }

    public function testRevokeWithoutSessionIs401(): void
    {
        $app = $this->getTestApp();
        $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);

        $response = $this->handle($app, '/v3/device/session/revoke', '', 'POST');

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('', (string)$response->getBody());
    }

    public function testFullFlowFromStartToEnrol(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $this->openProgrammeEnrolmentWindow($app, self::EVENT_SLUG);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Flow');
        $programme = $this->createProgramme($app, $event, $this->createSection($app, $event, false));

        $start = $app->handle($this->createPairingStartRequest(self::API_KEY));
        $deviceCode = $this->decodeJson($start)['deviceCode'];
        self::assertIsString($deviceCode);
        $pairing = $this->getService($app, DevicePairingRepository::class)->findByDeviceCode($deviceCode, $event)
            ?? throw new LogicException('started pairing not found');
        $this->getService($app, DevicePairingService::class)->approveEnteredCode(
            $pairing->userCode,
            $pairing->event,
            $participant,
        );

        $pollRequest = $this->createApiRequest('/v3/device/pairing/poll', self::API_KEY, 'POST');
        $pollRequest->getBody()->write(json_encode(['deviceCode' => $deviceCode], JSON_THROW_ON_ERROR));
        $poll = $this->decodeJson($app->handle($pollRequest));
        self::assertSame('approved', $poll['status']);
        $token = $poll['sessionToken'];
        self::assertIsString($token);

        $read = $this->handle($app, '/v3/programme/participant/session', $token);
        self::assertSame(200, $read->getStatusCode());
        self::assertSame(
            [
                'id' => $participant->id,
                'nickname' => 'Flow',
                'role' => 'ist',
                'subcamp' => null,
                'status' => 'paid',
                'personalCode' => null,
                'entryCode' => $participant->entryCode,
                'group' => null,
                'deals' => [],
            ],
            $this->decodeJson($read)['participant'],
        );

        $enrol = $this->handle($app, '/v3/programme/' . $programme->id . '/enrol', $token, 'POST');
        self::assertSame('{"ok":true}', (string)$enrol->getBody());
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function assertError(App $app, string $code, string $translationKey, string $path, string $token): void
    {
        $this->assertErrorResponse($app, $code, $translationKey, $path, $this->handle($app, $path, $token, 'POST'));
    }

    /**
     * @param App<ContainerInterface> $app
     * @param list<int> $withdrawFromIds
     */
    private function assertSwapError(
        App $app,
        string $code,
        string $translationKey,
        Programme $target,
        array $withdrawFromIds,
        string $token,
    ): void {
        $body = json_encode(['withdrawFrom' => $withdrawFromIds], JSON_THROW_ON_ERROR);

        $this->assertErrorResponse(
            $app,
            $code,
            $translationKey,
            '/v3/programme/' . $target->id . '/swap',
            $this->swap($app, $target->id, $token, $body),
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function assertErrorResponse(
        App $app,
        string $code,
        string $translationKey,
        string $path,
        Response $response,
    ): void {
        self::assertSame(400, $response->getStatusCode(), $code . ' on ' . $path);
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(
            [
                'error' => $code,
                'message' => $this->translate($app, $translationKey),
            ],
            $this->decodeJson($response),
            $path,
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function handle(App $app, string $path, string $token, string $method = 'GET'): Response
    {
        return $app->handle(
            $this->createApiRequest($path, self::API_KEY, $method)->withHeader(self::SESSION_HEADER, $token),
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function swap(App $app, int $programmeId, string $token, string $body): Response
    {
        $request = $this->createApiRequest('/v3/programme/' . $programmeId . '/swap', self::API_KEY, 'POST')
            ->withHeader(self::SESSION_HEADER, $token);
        $request->getBody()->write($body);

        return $app->handle($request);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function poll(App $app, string $deviceCode): Response
    {
        $request = $this->createApiRequest('/v3/device/pairing/poll', self::API_KEY, 'POST');
        $request->getBody()->write(json_encode(['deviceCode' => $deviceCode], JSON_THROW_ON_ERROR));

        return $app->handle($request);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function authorizeObrokEvent(App $app): Event
    {
        $event = $this->getObrokTestEvent($app);
        $this->mutateEventForTest($app->getContainer(), $event, ['endDay' => DateTimeUtils::getDateTime('+10 days')]);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, self::API_KEY);

        return $event;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createGroupLeader(App $app, string $role, Event $event, ?string $groupName): Participant
    {
        $leader = $this->getFreshParticipant(
            $app,
            $this->createParticipantWithStatus($app, $role, $event, UserStatus::Paid),
        );
        self::assertTrue($leader instanceof TroopLeader || $leader instanceof PatrolLeader);
        $leader->firstName = 'Petr';
        $leader->lastName = 'Novák';
        $leader->nickname = 'Bobr';
        $leader->patrolName = $groupName;
        $this->getService($app, ParticipantRepository::class)->persist($leader);

        return $leader;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function setTelephoneNumber(App $app, Participant $leader, ?string $telephoneNumber): void
    {
        $leader->telephoneNumber = $telephoneNumber;
        $this->getService($app, ParticipantRepository::class)->persist($leader);
    }

    /**
     * @param App<ContainerInterface> $app
     * @return array<mixed>
     */
    private function readSessionParticipant(App $app, Participant $participant, string $language = 'cs'): array
    {
        $response = $app->handle(
            $this->createApiRequest('/v3/programme/participant/session', self::API_KEY)
                ->withHeader(self::SESSION_HEADER, $this->createSession($app, $participant))
                ->withHeader('Accept-Language', $language),
        );

        self::assertSame(200, $response->getStatusCode());
        $sessionParticipant = $this->decodeJson($response)['participant'];
        self::assertIsArray($sessionParticipant);

        return $sessionParticipant;
    }

    /**
     * @param array<mixed> $participant
     * @return array<mixed>
     */
    private function getOnlyDeal(array $participant): array
    {
        self::assertIsArray($participant['deals']);
        self::assertCount(1, $participant['deals']);
        self::assertIsArray($participant['deals'][0]);

        return $participant['deals'][0];
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createSession(App $app, Participant $participant, ?DateTimeImmutable $expiresAt = null): string
    {
        $token = bin2hex(random_bytes(32));
        $this->createDeviceSession($app, $participant, $token, $expiresAt);

        return $token;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function findSession(App $app, string $token): DeviceSession
    {
        $tokenHash = DeviceSession::hashToken($token);

        return $this->getService($app, DeviceSessionRepository::class)->findByTokenHash($tokenHash)
            ?? throw new LogicException('session not found');
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function setUserStatus(App $app, Participant $participant, UserStatus $status): void
    {
        $user = $participant->getUserButNotNull();
        $user->status = $status;
        $this->getService($app, UserRepository::class)->persist($user);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createSection(App $app, Event $event, bool $isRequired): ProgrammeSection
    {
        return $this->createProgrammeSection($app->getContainer(), $event, isRequired: $isRequired);
    }

    /**
     * @param App<ContainerInterface> $app
     * @param list<ParticipantRole> $roles
     * @param list<string> $subcamps
     */
    private function createProgramme(
        App $app,
        Event $event,
        ProgrammeSection $section,
        bool $autoenrolled = false,
        array $roles = [ParticipantRole::Ist],
        ?int $capacity = 10,
        string $start = '2099-06-03 10:00',
        array $subcamps = [],
    ): Programme {
        $programme = new Programme();
        $programme->name = 'session programme';
        $programme->description = 'description';
        $programme->start = DateTimeUtils::getDateTime($start);
        $programme->end = DateTimeUtils::getDateTime($start . ' +2 hours');
        $programme->capacity = $capacity;
        $programme->isAutoenrolled = $autoenrolled;
        $programme->event = $event;
        $programme->section = $section;
        $programme->roles = $roles;
        $programme->subcamps = $subcamps;
        $this->getService($app, ProgrammeRepository::class)->persist($programme);

        return $programme;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function enrol(App $app, Programme $programme, Participant $participant): ProgrammeEnrolment
    {
        $enrolment = new ProgrammeEnrolment();
        $enrolment->programme = $programme;
        $enrolment->participant = $participant;
        $this->getService($app, ProgrammeEnrolmentRepository::class)->persist($enrolment);

        return $enrolment;
    }
}
