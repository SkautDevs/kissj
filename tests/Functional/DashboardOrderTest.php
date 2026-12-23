<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\ApiClient\ApiClientType;
use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRole;
use kissj\Participant\ParticipantRepository;
use kissj\Payment\PaymentStatus;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeEnrolmentRepository;
use kissj\Programme\ProgrammeRepository;
use kissj\User\UserStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class DashboardOrderTest extends AppTestCase
{
    private const string APP_BUTTON = '#<a class="btn" href="https://app\.example\.org/navigamus37/" target="_blank"'
        . ' rel="noopener">\s*Zobrazit programy v aplikaci akce\s*</a>#';

    /**
     * @param list<string> $expectedOrder
     */
    #[DataProvider('provideStatusOrders')]
    public function testCardsFollowTheStatus(UserStatus $status, array $expectedOrder): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->mutateEventForTest($app->getContainer(), $event, ['endDay' => DateTimeUtils::getDateTime('+10 days')]);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, 'dashboard-order-key');
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, $status);
        $this->createFinancesPayment($app, $event, PaymentStatus::Waiting, '100', participant: $ist);
        $this->enrol($app, $event, $ist);
        $this->createAutoenrolledProgramme($app, $event);

        $body = $this->renderDashboardBody($ist);

        $previousPosition = -1;
        foreach ($expectedOrder as $id) {
            $position = strpos($body, 'id="' . $id . '"');
            self::assertNotFalse($position, $id . ' is missing');
            self::assertGreaterThan($previousPosition, $position, $id . ' is out of order');
            $previousPosition = $position;
        }
        if ($status === UserStatus::Cancelled) {
            self::assertStringNotContainsString('id="dashboardDeals"', $body);
            self::assertStringNotContainsString('id="devicePairing"', $body);
            self::assertStringNotContainsString('id="dashboardProgrammes"', $body);
        }
    }

    /**
     * @return iterable<string, array{UserStatus, list<string>}>
     */
    public static function provideStatusOrders(): iterable
    {
        yield 'open' => [
            UserStatus::Open,
            [
                'dashboardHeader',
                'dashboardDetails',
                'dashboardDeals',
                'devicePairing',
                'dashboardPayment',
                'dashboardProgrammes',
            ],
        ];
        yield 'closed' => [
            UserStatus::Closed,
            [
                'dashboardHeader',
                'dashboardDeals',
                'devicePairing',
                'dashboardDetails',
                'dashboardPayment',
                'dashboardProgrammes',
            ],
        ];
        yield 'approved' => [
            UserStatus::Approved,
            [
                'dashboardHeader',
                'dashboardPayment',
                'dashboardDeals',
                'devicePairing',
                'dashboardDetails',
                'dashboardProgrammes',
            ],
        ];
        yield 'paid' => [
            UserStatus::Paid,
            [
                'dashboardHeader',
                'dashboardDeals',
                'devicePairing',
                'dashboardDetails',
                'dashboardPayment',
                'dashboardProgrammes',
            ],
        ];
        yield 'cancelled' => [UserStatus::Cancelled, ['dashboardHeader', 'dashboardDetails', 'dashboardPayment']];
    }

    public function testActionRowHoldsBothCardsSideBySide(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->mutateEventForTest($app->getContainer(), $event, ['endDay' => DateTimeUtils::getDateTime('+10 days')]);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, 'dashboard-row-key');
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);

        $body = $this->renderDashboardBody($ist);

        self::assertSame(1, substr_count($body, 'card-double-layout card-double-layout-center'));
        $rowStart = (int)strpos($body, 'card-double-layout');
        $row = substr($body, $rowStart, (int)strpos($body, 'id="dashboardDetails"') - $rowStart);
        self::assertSame(1, substr_count($row, 'card-double-layout card-double-layout-center'));
        self::assertSame(1, substr_count($row, 'card card-double" id="dashboardDeals"'));
        self::assertSame(1, substr_count($row, 'card card-double" id="devicePairing"'));
        self::assertSame(2, substr_count($row, '<div class="card '));
        self::assertGreaterThan(strpos($body, 'id="dashboardHeader"'), $rowStart);
    }

    public function testSingleActionCardStaysHalfWidth(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->mutateEventForTest($app->getContainer(), $event, ['endDay' => DateTimeUtils::getDateTime('+10 days')]);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, 'dashboard-single-key');
        $guest = $this->createParticipantWithStatus($app, 'guest', $event, UserStatus::Paid);

        $body = $this->renderDashboardBody($guest);

        self::assertSame(1, substr_count($body, 'card-double-layout card-double-layout-center'));
        self::assertStringNotContainsString('id="dashboardDeals"', $body);
        self::assertStringContainsString('card card-double" id="devicePairing"', $body);
    }

    public function testNoActionRowWithoutTrainingAndApp(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $guest = $this->createParticipantWithStatus($app, 'guest', $event, UserStatus::Paid);

        $body = $this->renderDashboardBody($guest);

        self::assertStringNotContainsString('card-double-layout', $body);
        self::assertStringNotContainsString('id="devicePairing"', $body);
        self::assertStringNotContainsString('id="dashboardDeals"', $body);
    }

    public function testFinishedTrainingStaysInTheActionRow(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->mutateEventForTest($app->getContainer(), $event, ['endDay' => DateTimeUtils::getDateTime('+10 days')]);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $this->finishTraining($app, $ist);

        $body = $this->renderDashboardBody($ist);

        $deals = strpos($body, 'id="dashboardDeals"');
        self::assertNotFalse($deals);
        self::assertStringContainsString(explode('%date%', $this->translate($app, 'deal.sfh-done'))[0], $body);
        self::assertLessThan(strpos($body, 'id="dashboardDetails"'), $deals);
        self::assertGreaterThan(strpos($body, 'card-double-layout'), $deals);
        self::assertStringContainsString('card card-double" id="dashboardDeals"', $body);
        self::assertStringNotContainsString('id="devicePairing"', $body);
    }

    public function testConnectedProgrammesCardLinksToTheApp(): void
    {
        $this->setEnv('EVENT_APP_URL', 'https://app.example.org/');
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, 'dashboard-link-key');
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $this->createDeviceSession($app, $ist);

        $body = $this->renderDashboardBody($ist);

        $card = $this->cardBody($body, 'devicePairing');
        self::assertStringContainsString('href="https://app.example.org/navigamus37/"', $card);
        self::assertStringContainsString($this->translate($app, 'device.pairing.openApp'), $card);
        self::assertStringContainsString('Zobrazit programy v aplikaci akce', $card);
    }

    public function testEnrolmentOpenLineShowsInTheProgrammesCard(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, 'dashboard-open-key');
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $line = $this->translate($app, 'device.pairing.enrolmentOpen');

        self::assertStringNotContainsString($line, $this->cardBody($this->renderDashboardBody($ist), 'devicePairing'));

        $this->openProgrammeEnrolmentWindow($app, 'navigamus37');

        self::assertStringContainsString($line, $this->cardBody($this->renderDashboardBody($ist), 'devicePairing'));
    }

    public function testThePairingCardLinksTheAppBeforeAnyDeviceIsPaired(): void
    {
        $this->setEnv('EVENT_APP_URL', 'https://app.example.org/');
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, 'dashboard-first-key');
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);

        $card = $this->cardBody($this->renderDashboardBody($ist), 'devicePairing');

        self::assertStringNotContainsString('<details', $card);
        self::assertSame(1, preg_match_all(self::APP_BUTTON, $card));
    }

    public function testMyProgrammesLinksTheApp(): void
    {
        $this->setEnv('EVENT_APP_URL', 'https://app.example.org/');
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, 'dashboard-list-link-key');
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $this->enrol($app, $event, $ist);

        $card = $this->cardBody($this->renderDashboardBody($ist), 'dashboardProgrammes');

        self::assertStringContainsString('dashboard order workshop', $card);
        self::assertSame(1, preg_match_all(self::APP_BUTTON, $card));
    }

    public function testNoAppLinkWithoutAnAppAddress(): void
    {
        $this->setEnv('EVENT_APP_URL', '');
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, 'dashboard-no-address-key');
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $this->enrol($app, $event, $ist);

        $body = $this->renderDashboardBody($ist);

        foreach (['devicePairing', 'dashboardProgrammes'] as $id) {
            self::assertStringNotContainsString('<a ', $this->cardBody($body, $id));
        }
    }

    public function testNoAppLinkWithoutAnEventAppClient(): void
    {
        $this->setEnv('EVENT_APP_URL', 'https://app.example.org/');
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $this->enrol($app, $event, $ist);

        $body = $this->renderDashboardBody($ist);

        self::assertStringContainsString('id="dashboardProgrammes"', $body);
        self::assertStringNotContainsString('id="devicePairing"', $body);
        self::assertStringNotContainsString('app.example.org', $body);
    }

    public function testMyProgrammesHasNothingButTheListAndTheAppLink(): void
    {
        $this->setEnv('EVENT_APP_URL', 'https://app.example.org/');
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, 'dashboard-list-key');
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $this->openProgrammeEnrolmentWindow($app, 'navigamus37');

        self::assertStringNotContainsString('id="dashboardProgrammes"', $this->renderDashboardBody($ist));

        $this->enrol($app, $event, $ist);

        $card = $this->cardBody($this->renderDashboardBody($ist), 'dashboardProgrammes');
        self::assertStringContainsString('dashboard order workshop', $card);
        self::assertSame(1, substr_count($card, '<a '));
        self::assertStringNotContainsString('<form', $card);
    }

    public function testPaymentCardHoldsPaymentReceiptAndTransfer(): void
    {
        $app = $this->getTestApp();
        $event = $this->getOwnerTransferEvent($app);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $payment = $this->createFinancesPayment(
            $app,
            $event,
            PaymentStatus::Paid,
            '100',
            '-1 day',
            participant: $ist,
        );

        $body = $this->renderDashboardBody($ist);

        $card = $this->cardBody($body, 'dashboardPayment');
        $header = $this->cardBody($body, 'dashboardHeader');
        foreach (
            [
                $payment->variableSymbol,
                $this->urlFor($app, 'downloadReceipt', $event),
                $this->urlFor($app, 'showTransferTicket', $event),
            ] as $needle
        ) {
            self::assertStringContainsString($needle, $card);
            self::assertStringNotContainsString($needle, $header);
        }
    }

    public function testLockButtonIsInsideTheDataCardOnce(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'pl', $event, UserStatus::Open);

        $body = $this->renderDashboardBody($leader);

        $lockUrl = $this->urlFor($app, 'pl-showCloseRegistration', $event);
        self::assertSame(1, substr_count($body, $lockUrl));
        self::assertStringContainsString($lockUrl, $this->cardBody($body, 'dashboardDetails'));
    }

    public function testPersonalCodeAndTieFormAreInsideTheDataCard(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTroopEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Open);
        self::assertNotNull($leader->tieCode);

        $body = $this->renderDashboardBody($leader);

        $card = $this->cardBody($body, 'dashboardDetails');
        self::assertStringContainsString($leader->tieCode, $card);
        self::assertStringContainsString($this->urlFor($app, 'tie-tp-by-tl', $event), $card);
        self::assertStringNotContainsString($leader->tieCode, $this->cardBody($body, 'dashboardHeader'));
    }

    public function testUntiedTroopParticipantHasTheTieFormInTheDataCard(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTroopEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Open);

        $body = $this->renderDashboardBody($participant);

        self::assertStringContainsString(
            $this->urlFor($app, 'tie-tp-by-tp', $event),
            $this->cardBody($body, 'dashboardDetails'),
        );
    }

    public function testTiedTroopParticipantSeesTroopAndSubcampInTheDataCard(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $leader = $this->createParticipantWithRole($app->getContainer(), 'tl', $event);
        $leader->subcamp = 'orange';
        $leader->firstName = 'Zdenek';
        $leader->lastName = 'Vedouciskupiny';
        $this->getService($app, ParticipantRepository::class)->persist($leader);
        $member = $this->createParticipantWithRole($app->getContainer(), 'tp', $event);
        $this->tieToTroop($app, $member, $leader);

        $body = $this->renderDashboardBody($member);

        $card = $this->cardBody($body, 'dashboardDetails');
        $header = $this->cardBody($body, 'dashboardHeader');
        self::assertStringContainsString('Vedouciskupiny', $card);
        self::assertStringContainsString('Oranžový', $card);
        self::assertStringNotContainsString('Vedouciskupiny', $header);
        self::assertStringNotContainsString('Oranžový', $header);
    }

    public function testSingleRoleHasOneCentredColumn(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);

        $body = $this->renderDashboardBody($ist);

        self::assertStringNotContainsString('card-divide', $this->cardBody($body, 'dashboardDetails'));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function enrol(App $app, Event $event, Participant $participant): void
    {
        $programme = $this->createProgramme($app, $event, 'dashboard order workshop', false);
        $this->getService($app, ProgrammeEnrolmentRepository::class)->create($programme, $participant);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createAutoenrolledProgramme(App $app, Event $event): void
    {
        $this->createProgramme($app, $event, 'dashboard order ceremony', true);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createProgramme(App $app, Event $event, string $name, bool $isAutoenrolled): Programme
    {
        $programme = new Programme();
        $programme->name = $name;
        $programme->description = 'description';
        $programme->start = DateTimeUtils::getDateTime('+5 days');
        $programme->end = DateTimeUtils::getDateTime('+5 days +2 hours');
        $programme->capacity = 3;
        $programme->isAutoenrolled = $isAutoenrolled;
        $programme->event = $event;
        $programme->section = $this->createProgrammeSection($app->getContainer(), $event);
        $programme->roles = [ParticipantRole::Ist];
        $this->getService($app, ProgrammeRepository::class)->persist($programme);

        return $programme;
    }
}
