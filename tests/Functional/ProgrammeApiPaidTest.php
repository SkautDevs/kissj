<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Order\OrderLineData;
use kissj\Order\OrderService;
use kissj\Order\ParticipantOrder;
use kissj\Order\Price;
use kissj\Participant\Admin\PaymentTransferService;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantRole;
use kissj\Participant\ParticipantService;
use kissj\Participant\Patrol\PatrolLeader;
use kissj\Participant\Patrol\PatrolParticipant;
use kissj\Payment\PaymentStatus;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeEnrolmentRepository;
use kissj\Programme\ProgrammeEnrolmentService;
use kissj\Programme\ProgrammeRepository;
use kissj\User\UserStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\App;
use Tests\AppTestCase;

class ProgrammeApiPaidTest extends AppTestCase
{
    private const string API_KEY = 'programme-api-paid-test-key';
    private const string DEFAULT_EVENT_SLUG = 'test-event-slug';
    private const string SESSION_HEADER = 'X-Kissj-Device-Session';
    private const string SESSION_PATH = '/v3/programme/participant/session';

    public function testListSaysThatAProgrammeIsPaidWithoutAnyAmount(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $paid = $this->createProgramme($app, $event, 'Lezení', ['pl' => 98765, 'pp' => 87654], '2099-06-03 10:00');
        $paid->roles = [ParticipantRole::PatrolLeader, ParticipantRole::PatrolParticipant];
        $this->getService($app, ProgrammeRepository::class)->persist($paid);
        $free = $this->createProgramme($app, $event, 'Zdarma', []);

        $response = $app->handle($this->createApiRequest('/v3/programme/list', self::API_KEY));

        self::assertStringNotContainsString('98765', (string)$response->getBody());
        self::assertStringNotContainsString('87654', (string)$response->getBody());
        $programmes = $this->decodeJson($response)['programmes'];
        self::assertIsArray($programmes);
        $programmesById = array_column($programmes, null, 'id');
        self::assertSame(
            [
                'id' => $paid->id,
                'name' => 'Lezení',
                'sectionId' => $paid->section->id,
                'description' => 'description',
                'place' => '',
                'placeId' => null,
                'start' => '2099-06-03T10:00:00+02:00',
                'end' => '2099-06-03T12:00:00+02:00',
                'isAutoenrolled' => false,
                'isOpen' => false,
                'isPaid' => true,
                'targetRoles' => ['pl', 'pp'],
                'targetSubcamps' => [],
                'images' => [],
            ],
            $programmesById[$paid->id],
        );
        self::assertIsArray($programmesById[$free->id]);
        self::assertFalse($programmesById[$free->id]['isPaid']);
    }

    public function testOfferCarriesThePriceOfTheParticipant(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $leader = $this->createPatrolLeader($app, $event, 6);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150, 'pl' => 200, 'pp' => 100]);

        $session = $this->readSession($app, $this->createToken($app, $leader));

        self::assertSame(['participant', 'programmes', 'offers', 'orders'], array_keys($session));
        self::assertSame(
            [
                [
                    'programmeId' => $programme->id,
                    'price' => 800,
                    'currency' => 'Kč',
                    'payerPrice' => 200,
                    'memberPrice' => 100,
                    'memberCount' => 6,
                    'due' => DateTimeUtils::formatAtom($programme->start),
                ],
            ],
            $session['offers'],
        );
        self::assertSame([], $session['orders']);
    }

    public function testOffersAreOnlyForWhatTheParticipantWouldPayFor(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programmeRepository = $this->getService($app, ProgrammeRepository::class);
        $leader = $this->createPatrolLeader($app, $event, 2);
        $leader->subcamp = 'red';
        $this->getService($app, ParticipantRepository::class)->persist($leader);
        $prices = ['pl' => 200, 'pp' => 100];

        $ownSubcamp = $this->createProgramme($app, $event, 'Můj subcamp', $prices);
        $ownSubcamp->subcamps = ['red'];
        $programmeRepository->persist($ownSubcamp);
        $enrolled = $this->createProgramme($app, $event, 'Přihlášený', $prices, '+4 days');
        $this->getService($app, ProgrammeEnrolmentService::class)->enrol($leader, $enrolled->id, 400);

        $this->createProgramme($app, $event, 'Zdarma', []);
        $this->createProgramme($app, $event, 'Placený pro jiné', ['ist' => 150]);
        $membersOnly = $this->createProgramme($app, $event, 'Jen pro členy', $prices);
        $membersOnly->roles = [ParticipantRole::PatrolParticipant];
        $programmeRepository->persist($membersOnly);
        $otherSubcamp = $this->createProgramme($app, $event, 'Jiný subcamp', $prices);
        $otherSubcamp->subcamps = ['blue'];
        $programmeRepository->persist($otherSubcamp);
        $autoenrolled = $this->createProgramme($app, $event, 'Pevný', $prices);
        $autoenrolled->isAutoenrolled = true;
        $programmeRepository->persist($autoenrolled);
        $deleted = $this->createProgramme($app, $event, 'Smazaný', $prices);
        $deleted->deletedAt = DateTimeUtils::getDateTime();
        $programmeRepository->persist($deleted);
        $otherEvent = $this->getTypedTestEvent($app, 'navigamus', 'programme-api-paid-other');
        $this->createProgramme($app, $otherEvent, 'Cizí', $prices);

        $offers = $this->readSession($app, $this->createToken($app, $leader))['offers'];

        self::assertIsArray($offers);
        self::assertSame([$ownSubcamp->id, $enrolled->id], array_column($offers, 'programmeId'));
    }

    public function testAProgrammeThatStartedIsPaidButNotOffered(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $this->createProgramme($app, $event, 'Už běží', ['ist' => 150], '-1 hour');

        $listed = $this->decodeJson($app->handle($this->createApiRequest('/v3/programme/list', self::API_KEY)));
        $session = $this->readSession(
            $app,
            $this->createToken($app, $this->createPaidIstOnEvent($app, $event, 'late')),
        );

        self::assertIsArray($listed['programmes']);
        self::assertSame([true], array_column($listed['programmes'], 'isPaid'));
        self::assertSame([], $session['offers']);
    }

    public function testFreeProgrammeNeedsNoConfirmedPrice(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $token = $this->createToken($app, $this->createPaidIstOnEvent($app, $event, 'visitor'));
        $first = $this->createProgramme($app, $event, 'Zdarma', []);
        $second = $this->createProgramme($app, $event, 'Taky zdarma', [], '+4 days');

        $withoutBody = $this->enrol($app, $first, $token);
        $withZero = $this->enrol($app, $second, $token, '{"confirmedPrice":0}');

        self::assertSame(200, $withoutBody->getStatusCode());
        self::assertSame('{"ok":true}', (string)$withoutBody->getBody());
        self::assertSame(200, $withZero->getStatusCode());
        self::assertSame([], $this->ordersOf($app, $event));
    }

    #[DataProvider('bodiesThatAreNoObject')]
    public function testEnrolBodyThatIsNoObjectConfirmsNoPrice(string $body): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $token = $this->createToken($app, $this->createPaidIstOnEvent($app, $event, 'visitor'));
        $free = $this->createProgramme($app, $event, 'Zdarma', []);
        $priced = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150], '+4 days');

        $enrolled = $this->enrol($app, $free, $token, $body);

        self::assertSame(200, $enrolled->getStatusCode());
        self::assertSame('{"ok":true}', (string)$enrolled->getBody());
        $this->assertRefused('priceNotConfirmed', $this->enrol($app, $priced, $token, $body));
        $programmes = $this->readSession($app, $token)['programmes'];
        self::assertIsArray($programmes);
        self::assertSame([$free->id], array_column($programmes, 'id'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function bodiesThatAreNoObject(): array
    {
        return [
            'an empty list' => ['[]'],
            'broken JSON' => ['{"confirmedPrice":'],
        ];
    }

    public function testPaidProgrammeFromTheConfirmedPriceToThePayment(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['pl' => 200, 'pp' => 100]);
        $token = $this->createToken($app, $this->createPatrolLeader($app, $event, 6));

        $this->assertRefused('priceNotConfirmed', $this->enrol($app, $programme, $token));
        $this->assertRefused(
            'priceNotConfirmed',
            $this->enrol($app, $programme, $token, '{"confirmedPrice":200}'),
        );
        self::assertSame([], $this->readSession($app, $token)['orders']);

        $enrolled = $this->enrol($app, $programme, $token, '{"confirmedPrice":800}');

        self::assertSame(200, $enrolled->getStatusCode());
        self::assertSame('{"ok":true}', (string)$enrolled->getBody());
        $variableSymbol = $this->ordersOf($app, $event)[0]->payment->variableSymbol;
        self::assertSame(
            [
                [
                    'programmeId' => $programme->id,
                    'status' => 'waiting',
                    'payment' => [
                        'price' => 800,
                        'currency' => 'Kč',
                        'due' => DateTimeUtils::formatAtom($programme->start),
                        'accountNumber' => '19-2000145399/0800',
                        'iban' => 'CZ65 0800 0000 1920 0014 5399',
                        'swift' => 'GIBACZPX',
                        'variableSymbol' => $variableSymbol,
                        'constantSymbol' => '0308',
                        'note' => 'navigamus37 Vlci Jan Novák',
                        'qrPayment' => 'SPD*1.0*ACC:CZ6508000000192000145399+GIBACZPX*AM:800*CC:CZK'
                            . '*MSG:navigamus37 Vlci Jan Novak*X-KS:0308*X-VS:' . $variableSymbol,
                    ],
                ],
            ],
            $this->readSession($app, $token)['orders'],
        );

        $this->payNewestOrder($app, $event);

        self::assertSame(
            [['programmeId' => $programme->id, 'status' => 'paid', 'payment' => null]],
            $this->readSession($app, $token)['orders'],
        );
        $this->assertRefused('paidLocked', $this->post($app, $programme, 'withdraw', $token));
    }

    public function testAWaivedOrderHasNoPayment(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150]);
        $token = $this->createToken($app, $this->createPaidIstOnEvent($app, $event, 'buyer'));
        $this->enrol($app, $programme, $token, '{"confirmedPrice":150}');

        $this->getService($app, ParticipantService::class)
            ->cancelPayment($this->ordersOf($app, $event)[0]->payment, 'reason');

        self::assertSame(
            [['programmeId' => $programme->id, 'status' => 'waived', 'payment' => null]],
            $this->readSession($app, $token)['orders'],
        );
    }

    public function testAnOrderIsGoneAfterTheParticipantLeaves(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150]);
        $token = $this->createToken($app, $this->createPaidIstOnEvent($app, $event, 'buyer'));
        $this->enrol($app, $programme, $token, '{"confirmedPrice":150}');

        self::assertSame(200, $this->post($app, $programme, 'withdraw', $token)->getStatusCode());

        self::assertSame([], $this->readSession($app, $token)['orders']);
    }

    public function testAnExpiredOrderIsListedOncePerProgrammeUntilTheParticipantEnrolsAgain(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $again = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150], '+43 days');
        $other = $this->createProgramme($app, $event, 'Lanovka', ['ist' => 90], '+44 days');
        $token = $this->createToken($app, $this->createPaidIstOnEvent($app, $event, 'buyer'));
        $this->enrol($app, $again, $token, '{"confirmedPrice":150}');
        $this->expireOrders($app, $event);
        $this->enrol($app, $again, $token, '{"confirmedPrice":150}');
        $this->enrol($app, $other, $token, '{"confirmedPrice":90}');
        $this->expireOrders($app, $event);
        self::assertCount(3, $this->ordersOf($app, $event));

        $expired = $this->readSession($app, $token);

        self::assertSame([], $expired['programmes']);
        self::assertSame(
            [
                ['programmeId' => $other->id, 'status' => 'expired', 'payment' => null],
                ['programmeId' => $again->id, 'status' => 'expired', 'payment' => null],
            ],
            $expired['orders'],
        );

        $this->enrol($app, $again, $token, '{"confirmedPrice":150}');

        $orders = $this->readSession($app, $token)['orders'];
        self::assertIsArray($orders);
        self::assertSame(
            [$again->id => 'waiting', $other->id => 'expired'],
            array_column($orders, 'status', 'programmeId'),
        );
    }

    public function testAnExpiredOrderStaysGoneAfterTheParticipantEnrolsAgainAndLeaves(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150], '+43 days');
        $token = $this->createToken($app, $this->createPaidIstOnEvent($app, $event, 'buyer'));
        $this->enrol($app, $programme, $token, '{"confirmedPrice":150}');
        $this->expireOrders($app, $event);
        $this->enrol($app, $programme, $token, '{"confirmedPrice":150}');

        self::assertSame(200, $this->post($app, $programme, 'withdraw', $token)->getStatusCode());

        self::assertSame([], $this->readSession($app, $token)['orders']);
    }

    public function testAnExpiredOrderStaysGoneAfterAPaidOneIsLeftForARefund(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150], '+43 days');
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $token = $this->createToken($app, $ist);
        $this->enrol($app, $programme, $token, '{"confirmedPrice":150}');
        $this->expireOrders($app, $event);
        $this->enrol($app, $programme, $token, '{"confirmedPrice":150}');
        $this->payNewestOrder($app, $event);

        $this->getService($app, ProgrammeEnrolmentService::class)->adminRemove($programme, $ist);

        self::assertSame('toRefund', $this->ordersOf($app, $event)[0]->getStatus()->value);
        self::assertSame([], $this->readSession($app, $token)['orders']);
    }

    public function testAnExpiredOrderIsGoneOnceItsProgrammeStartsOrIsDeleted(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $started = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150], '+43 days');
        $deleted = $this->createProgramme($app, $event, 'Lanovka', ['ist' => 90], '+44 days');
        $token = $this->createToken($app, $this->createPaidIstOnEvent($app, $event, 'buyer'));
        $this->enrol($app, $started, $token, '{"confirmedPrice":150}');
        $this->enrol($app, $deleted, $token, '{"confirmedPrice":90}');
        $this->expireOrders($app, $event);
        $orders = $this->readSession($app, $token)['orders'];
        self::assertIsArray($orders);
        self::assertCount(2, $orders);

        $started->start = DateTimeUtils::getDateTime('-1 minute');
        $this->getService($app, ProgrammeRepository::class)->persist($started);
        $deleted->deletedAt = DateTimeUtils::getDateTime();
        $this->getService($app, ProgrammeRepository::class)->persist($deleted);

        self::assertSame([], $this->readSession($app, $token)['orders']);
    }

    public function testAnOrderForAMemberIsListedToTheMemberAndNotToTheLeader(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['pl' => 200, 'pp' => 100], '+43 days');
        $expiring = $this->createProgramme($app, $event, 'Lanovka', ['pl' => 200, 'pp' => 90], '+44 days');
        $member = $this->createPatrolMemberOnEvent($app, $event, 'Bobek');
        $enrolmentService = $this->getService($app, ProgrammeEnrolmentService::class);
        $enrolmentService->adminAssign($expiring, $member);
        $this->expireOrders($app, $event);
        $enrolmentService->adminAssign($programme, $member);
        self::assertSame($member->patrolLeader->id, $this->ordersOf($app, $event)[0]->participant->id);

        $memberOrders = $this->readSession($app, $this->createToken($app, $member))['orders'];
        self::assertIsArray($memberOrders);
        self::assertSame(
            [$programme->id => 'waiting', $expiring->id => 'expired'],
            array_column($memberOrders, 'status', 'programmeId'),
        );
        self::assertSame(
            [],
            $this->readSession($app, $this->createToken($app, $member->patrolLeader))['orders'],
        );
    }

    public function testAPaidOrderIsListedToTheRecipientOfATicketAndNotToTheGiver(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150]);
        $giver = $this->createPaidIstOnEvent($app, $event, 'giver');
        $this->createFinancesPayment($app, $event, PaymentStatus::Paid, '500', participant: $giver);
        $recipient = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $giverToken = $this->createToken($app, $giver);
        $recipientToken = $this->createToken($app, $recipient);
        $this->enrol($app, $programme, $giverToken, '{"confirmedPrice":150}');
        $this->payNewestOrder($app, $event);

        $this->transferTicket($app, $giver, $recipient);

        self::assertSame(
            [['programmeId' => $programme->id, 'status' => 'paid', 'payment' => null]],
            $this->readSession($app, $recipientToken)['orders'],
        );
        self::assertSame([], $this->readSession($app, $giverToken)['orders']);
        $this->assertRefused('paidLocked', $this->post($app, $programme, 'withdraw', $recipientToken));
    }

    public function testAPaidOrderOfATransferredTicketReplacesTheExpiredOneOfTheRecipient(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150], '+43 days');
        $giver = $this->createPaidIstOnEvent($app, $event, 'giver');
        $this->createFinancesPayment($app, $event, PaymentStatus::Paid, '500', participant: $giver);
        $recipient = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $token = $this->createToken($app, $recipient);
        $this->enrol($app, $programme, $this->createToken($app, $giver), '{"confirmedPrice":150}');
        $this->payNewestOrder($app, $event);
        $this->getService($app, ProgrammeEnrolmentService::class)->adminAssign($programme, $recipient);
        $this->expireOrders($app, $event);
        self::assertSame(
            [['programmeId' => $programme->id, 'status' => 'expired', 'payment' => null]],
            $this->readSession($app, $token)['orders'],
        );

        $this->transferTicket($app, $giver, $recipient);

        self::assertSame(
            [['programmeId' => $programme->id, 'status' => 'paid', 'payment' => null]],
            $this->readSession($app, $token)['orders'],
        );

        $this->getService($app, ProgrammeEnrolmentService::class)
            ->adminRemove($programme, $this->getFreshParticipant($app, $recipient));

        self::assertSame(
            ['expired', 'toRefund'],
            array_map(
                static fn (ParticipantOrder $order): string => $order->getStatus()->value,
                $this->ordersOf($app, $event),
            ),
        );
        self::assertSame([], $this->readSession($app, $token)['orders']);
    }

    public function testAnExpiredOrderOfTheGiverStaysGoneAfterTheTicketIsTransferred(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150], '+43 days');
        $giver = $this->createPaidIstOnEvent($app, $event, 'giver');
        $this->createFinancesPayment($app, $event, PaymentStatus::Paid, '500', participant: $giver);
        $recipient = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $token = $this->createToken($app, $giver);
        $this->enrol($app, $programme, $token, '{"confirmedPrice":150}');
        $this->expireOrders($app, $event);
        $this->enrol($app, $programme, $token, '{"confirmedPrice":150}');
        $this->payNewestOrder($app, $event);

        $this->transferTicket($app, $giver, $recipient);

        self::assertSame([], $this->readSession($app, $token)['orders']);
        self::assertSame(
            [['programmeId' => $programme->id, 'status' => 'paid', 'payment' => null]],
            $this->readSession($app, $this->createToken($app, $recipient))['orders'],
        );
    }

    #[DataProvider('invalidConfirmedPrices')]
    public function testInvalidConfirmedPriceAnswersPlainText(string $confirmedPrice): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $old = $this->createProgramme($app, $event, 'Zdarma', []);
        $priced = $this->createProgramme($app, $event, 'Lezení', ['ist' => 800], '+4 days');
        $token = $this->createToken($app, $this->createPaidIstOnEvent($app, $event, 'buyer'));
        $this->enrol($app, $old, $token);

        $responses = [
            $this->enrol($app, $priced, $token, '{"confirmedPrice":' . $confirmedPrice . '}'),
            $this->swap(
                $app,
                $priced,
                $token,
                '{"withdrawFrom":[' . $old->id . '],"confirmedPrice":' . $confirmedPrice . '}',
            ),
        ];

        foreach ($responses as $response) {
            self::assertSame(400, $response->getStatusCode());
            self::assertSame('text/plain', $response->getHeaderLine('Content-Type'));
            self::assertSame('Invalid confirmedPrice', (string)$response->getBody());
        }
        self::assertSame([], $this->ordersOf($app, $event));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidConfirmedPrices(): array
    {
        return [
            'a numeric string' => ['"800"'],
            'a negative number' => ['-1'],
            'a fraction' => ['8.5'],
            'null' => ['null'],
            'a boolean' => ['true'],
            'a list' => ['[800]'],
        ];
    }

    public function testAMalformedWithdrawFromIsReportedBeforeAnInvalidPrice(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150]);
        $token = $this->createToken($app, $this->createPaidIstOnEvent($app, $event, 'buyer'));

        $response = $this->swap($app, $programme, $token, '{"withdrawFrom":[],"confirmedPrice":"150"}');

        self::assertSame('Invalid withdrawFrom', (string)$response->getBody());
    }

    public function testSwapWithAPrice(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $old = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150]);
        $new = $this->createProgramme($app, $event, 'Lanovka', ['ist' => 90]);
        $token = $this->createToken($app, $this->createPaidIstOnEvent($app, $event, 'buyer'));
        $this->enrol($app, $old, $token, '{"confirmedPrice":150}');

        $this->assertRefused(
            'priceNotConfirmed',
            $this->swap($app, $new, $token, '{"withdrawFrom":[' . $old->id . ']}'),
        );
        $swapped = $this->swap($app, $new, $token, '{"withdrawFrom":[' . $old->id . '],"confirmedPrice":90}');

        self::assertSame(200, $swapped->getStatusCode());
        $orders = $this->readSession($app, $token)['orders'];
        self::assertIsArray($orders);
        self::assertSame([$new->id => 'waiting'], array_column($orders, 'status', 'programmeId'));

        $this->payNewestOrder($app, $event);

        $this->assertRefused(
            'paidLocked',
            $this->swap($app, $old, $token, '{"withdrawFrom":[' . $new->id . '],"confirmedPrice":150}'),
        );
    }

    public function testEventWithoutPaidProgrammesHasNoPricesAndNoOrders(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::DEFAULT_EVENT_SLUG, self::API_KEY);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150]);
        $ist = $this->createPaidIstOnEvent($app, $event, 'visitor');
        $enrolment = $this->getService($app, ProgrammeEnrolmentRepository::class)->create($programme, $ist);
        $this->getService($app, OrderService::class)
            ->place($ist, [new OrderLineData('Lezení', new Price(150, 0, 0), $enrolment)]);

        $session = $this->readSession($app, $this->createToken($app, $ist));

        self::assertIsArray($session['programmes']);
        self::assertSame([$programme->id => false], array_column($session['programmes'], 'isPaid', 'id'));
        self::assertSame([], $session['offers']);
        self::assertSame([], $session['orders']);
    }

    public function testSessionQueryCountDoesNotGrowWithPaidProgrammes(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $leader = $this->createPatrolLeader($app, $event, 3);
        $request = $this->createSessionRequest($this->createToken($app, $leader));
        $queryCounter = $this->attachQueryCounter($app);

        $this->createExpiredAndWaitingOrders($app, $event, $leader, 2, 43);
        $queriesWithFourOrders = $this->countQueriesOf($app, $queryCounter, $request);

        $this->createExpiredAndWaitingOrders($app, $event, $leader, 3, 50);
        $queriesWithTenOrders = $this->countQueriesOf($app, $queryCounter, $request);

        $session = $this->decodeJson($app->handle($request));
        self::assertIsArray($session['offers']);
        self::assertCount(10, $session['offers']);
        self::assertIsArray($session['orders']);
        self::assertSame(
            [...array_fill(0, 3, 'waiting'), ...array_fill(0, 7, 'expired')],
            array_column($session['orders'], 'status'),
        );
        self::assertSame($queriesWithFourOrders, $queriesWithTenOrders);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createExpiredAndWaitingOrders(
        App $app,
        Event $event,
        Participant $leader,
        int $count,
        int $firstDay,
    ): void {
        $enrolmentService = $this->getService($app, ProgrammeEnrolmentService::class);
        for ($i = 0; $i < $count; $i++) {
            $programme = $this->createProgramme(
                $app,
                $event,
                'Lezení',
                ['pl' => 200, 'pp' => 100],
                '+' . ($firstDay + $i) . ' days',
            );
            $enrolmentService->enrol($leader, $programme->id, 500);
        }
        $this->expireOrders($app, $event);
        for ($i = 0; $i < $count; $i++) {
            $programme = $this->createProgramme(
                $app,
                $event,
                'Lanovka',
                ['pl' => 200, 'pp' => 100],
                '+' . ($firstDay + $count + $i) . ' days',
            );
            $enrolmentService->enrol($leader, $programme->id, 500);
        }
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function prepareEvent(App $app): Event
    {
        $slug = $this->getNavigamusTestEvent($app)->slug;
        $this->openProgrammeEnrolmentWindow($app, $slug);
        $event = $this->authorizeEventForApi($app, $slug, self::API_KEY);
        $this->initializeMailerSettings($app, $event);
        $this->mutateEventForTest($app->getContainer(), $event, [
            'currency' => 'Kč',
            'accountNumber' => '19-2000145399/0800',
            'iban' => 'CZ65 0800 0000 1920 0014 5399',
            'swift' => 'GIBACZPX',
            'constantSymbol' => '0308',
        ]);
        $this->defineRequestGlobalsOfTwig($app);

        return $event;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function defineRequestGlobalsOfTwig(App $app): void
    {
        $app->handle($this->createApiRequest('/v3/programme/list', self::API_KEY));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function transferTicket(App $app, Participant $giver, Participant $recipient): void
    {
        $this->getService($app, PaymentTransferService::class)->transferPayment(
            $this->getFreshParticipant($app, $giver),
            $this->getFreshParticipant($app, $recipient),
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function expireOrders(App $app, Event $event): void
    {
        $this->getService($app, OrderService::class)->expireDue($event, DateTimeUtils::getDateTime('+30 days'));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createPatrolLeader(App $app, Event $event, int $memberCount): Participant
    {
        $participantRepository = $this->getService($app, ParticipantRepository::class);
        $leader = $this->getFreshParticipant(
            $app,
            $this->createParticipantWithStatus($app, 'pl', $event, UserStatus::Paid),
        );
        self::assertInstanceOf(PatrolLeader::class, $leader);
        $leader->firstName = 'Jan';
        $leader->lastName = 'Novák';
        $leader->patrolName = 'Vlci';
        $participantRepository->persist($leader);
        for ($i = 0; $i < $memberCount; $i++) {
            $member = new PatrolParticipant();
            $member->patrolLeader = $leader;
            $participantRepository->persist($member);
        }

        return $this->getFreshParticipant($app, $leader);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createToken(App $app, Participant $participant): string
    {
        $token = bin2hex(random_bytes(32));
        $this->createDeviceSession($app, $participant, $token);

        return $token;
    }

    private function createSessionRequest(string $token): Request
    {
        return $this->createApiRequest(self::SESSION_PATH, self::API_KEY)->withHeader(self::SESSION_HEADER, $token);
    }

    /**
     * @param App<ContainerInterface> $app
     * @return array<string, mixed>
     */
    private function readSession(App $app, string $token): array
    {
        $response = $app->handle($this->createSessionRequest($token));
        self::assertSame(200, $response->getStatusCode());

        return $this->decodeJson($response);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function enrol(App $app, Programme $programme, string $token, string $body = ''): Response
    {
        return $this->post($app, $programme, 'enrol', $token, $body);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function swap(App $app, Programme $programme, string $token, string $body): Response
    {
        return $this->post($app, $programme, 'swap', $token, $body);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function post(
        App $app,
        Programme $programme,
        string $action,
        string $token,
        string $body = '',
    ): Response {
        $request = $this->createApiRequest(
            '/v3/programme/' . $programme->id . '/' . $action,
            self::API_KEY,
            'POST',
        )->withHeader(self::SESSION_HEADER, $token);
        $request->getBody()->write($body);

        return $app->handle($request);
    }

    private function assertRefused(string $code, Response $response): void
    {
        self::assertSame(400, $response->getStatusCode());
        $body = $this->decodeJson($response);
        self::assertSame(['error', 'message'], array_keys($body));
        self::assertSame($code, $body['error']);
    }

    /**
     * @param App<ContainerInterface> $app
     * @param array<string, int> $prices
     */
    private function createProgramme(
        App $app,
        Event $event,
        string $name,
        array $prices,
        string $start = '+3 days',
    ): Programme {
        $programme = new Programme();
        $programme->name = $name;
        $programme->description = 'description';
        $programme->start = DateTimeUtils::getDateTime($start);
        $programme->end = DateTimeUtils::getDateTime($start)->modify('+2 hours');
        $programme->capacity = 10;
        $programme->isAutoenrolled = false;
        $programme->event = $event;
        $programme->section = $this->createProgrammeSection($app->getContainer(), $event);
        $programme->subcamps = [];
        $programme->roles = ParticipantRole::all();
        $programme->prices = $prices;
        $this->getService($app, ProgrammeRepository::class)->persist($programme);

        return $programme;
    }
}
