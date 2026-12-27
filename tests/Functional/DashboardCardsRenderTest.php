<?php

declare(strict_types=1);

namespace Tests\Functional;

use DOMDocument;
use DOMElement;
use DOMXPath;
use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Participant\Troop\TroopLeaderRepository;
use kissj\Participant\Troop\TroopParticipantRepository;
use kissj\Payment\PaymentService;
use kissj\Payment\PaymentStatus;
use kissj\User\User;
use kissj\User\UserRepository;
use kissj\User\UserService;
use kissj\User\UserStatus;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class DashboardCardsRenderTest extends AppTestCase
{
    private const string CARD = 'contains(concat(" ", normalize-space(@class), " "), " card ")';
    private const string LOCK_LINK = '//a[substring(@href, string-length(@href) - string-length("/closeRegistration") '
        . '+ 1) = "/closeRegistration"]';
    private const string TL_TIE_FORM = '//form[substring(@action, string-length(@action) - '
        . 'string-length("/tieParticipantToTroopByLeader") + 1) = "/tieParticipantToTroopByLeader"]';
    private const string TP_TIE_FORM = '//form[substring(@action, string-length(@action) - '
        . 'string-length("/tieParticipantToTroopByParticipant") + 1) = "/tieParticipantToTroopByParticipant"]';

    public function testOpenTroopLeaderHasTieFormAndLockInTheDataCard(): void
    {
        $xpath = $this->renderDashboard('tl', UserStatus::Open);

        $tieForm = $this->single($xpath, self::TL_TIE_FORM);
        $this->assertInDataCard($xpath, $tieForm);
        $this->assertLockInDataCard($xpath, '/participant/closeRegistration');
    }

    public function testOpenPatrolLeaderHasAddParticipantAndLockInTheDataCard(): void
    {
        $xpath = $this->renderDashboard('pl', UserStatus::Open);

        $this->assertInDataCard($xpath, $this->single($xpath, '//a[contains(@href, "/patrol/addParticipant")]'));
        $this->assertLockInDataCard($xpath, '/patrol/closeRegistration');
    }

    public function testOpenTroopParticipantWithoutTroopHasTieFormAndLockInTheDataCard(): void
    {
        $xpath = $this->renderDashboard('tp', UserStatus::Open);

        $this->assertInDataCard($xpath, $this->single($xpath, self::TP_TIE_FORM));
        $this->assertLockInDataCard($xpath, '/participant/closeRegistration');
    }

    public function testClosedTroopParticipantWithoutTroopStillHasTieFormInTheDataCardAndNoLock(): void
    {
        $xpath = $this->renderDashboard('tp', UserStatus::Closed);

        $this->assertInDataCard($xpath, $this->single($xpath, self::TP_TIE_FORM));
        self::assertSame(0, $this->countNodes($xpath, self::LOCK_LINK));
    }

    public function testOpenTroopParticipantWithTroopHasTroopAndLockInTheDataCard(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));

        $leaderUser = $this->createParticipantUser($app, $event, 'tl', UserStatus::Open);
        $troopLeaderRepository = $this->getService($app, TroopLeaderRepository::class);
        $troopLeader = $troopLeaderRepository->getFromUser($leaderUser);
        $troopLeader->patrolName = 'Dashboard Cards Troop';
        $troopLeaderRepository->persist($troopLeader);

        $participantUser = $this->createParticipantUser($app, $event, 'tp', UserStatus::Open);
        $troopParticipantRepository = $this->getService($app, TroopParticipantRepository::class);
        $troopParticipant = $troopParticipantRepository->getFromUser($participantUser);
        $troopParticipant->troopLeader = $troopLeader;
        $troopParticipantRepository->persist($troopParticipant);

        $xpath = $this->requestDashboard($participantUser, $event);

        self::assertSame(0, $this->countNodes($xpath, self::TP_TIE_FORM));
        $this->assertInDataCard($xpath, $this->single($xpath, '//h2[contains(., "Dashboard Cards Troop")]'));
        $this->assertLockInDataCard($xpath, '/participant/closeRegistration');
    }

    public function testOpenIstHasOneColumnAndLockInTheDataCard(): void
    {
        $xpath = $this->renderDashboard('ist', UserStatus::Open);

        $this->assertLockInDataCard($xpath, '/participant/closeRegistration');
        self::assertSame(0, $this->countNodes($xpath, '//div[@id="dashboardDetails"]//div[@class="card-divide"]'));
    }

    public function testClosedTroopLeaderHasNoTieFormAndNoLock(): void
    {
        $xpath = $this->renderDashboard('tl', UserStatus::Closed);

        self::assertSame(0, $this->countNodes($xpath, self::TL_TIE_FORM));
        self::assertSame(0, $this->countNodes($xpath, self::LOCK_LINK));
    }

    public function testEveryPaymentSaysWhatItIsFor(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $this->createFinancesPayment($app, $event, PaymentStatus::Paid, '450', participant: $participant);
        $paymentService = $this->getService($app, PaymentService::class);
        $paymentService->createAndPersistNewCustomPayment($participant, 300, 'sleva pro Jana');
        $paymentService->createAndPersistNewOrderPayment(
            $participant,
            150,
            'Climbing',
            DateTimeUtils::getDateTime('+3 days'),
        );

        $xpath = $this->requestDashboard($participant->getUserButNotNull(), $event);

        $prices = [450 => 'Registrace', 300 => 'Registrace', 150 => 'Climbing'];
        foreach ($prices as $price => $purpose) {
            $payment = $this->single(
                $xpath,
                sprintf('//div[@id="dashboardPayment"]//div[@class="payment"][contains(., "%d Kč")]', $price),
            );
            self::assertStringContainsString('Účel platby: ' . $purpose, $payment->textContent);
        }
        self::assertSame(0, $this->countNodes($xpath, '//*[contains(text(), "sleva pro Jana")]'));
    }

    public function testOnlyAWaitingOrderSaysWhenItIsDue(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $this->createFinancesPayment($app, $event, PaymentStatus::Waiting, '450', participant: $participant);
        $paymentService = $this->getService($app, PaymentService::class);
        $due = DateTimeUtils::getDateTime('2099-06-05 10:00');
        $paymentService->confirmPayment(
            $paymentService->createAndPersistNewOrderPayment($participant, 200, 'Rafting', $due),
        );
        $paymentService->createAndPersistNewOrderPayment($participant, 150, 'Climbing', $due);

        $xpath = $this->requestDashboard($participant->getUserButNotNull(), $event);

        $card = $this->single($xpath, '//div[@id="dashboardPayment"]')->textContent;
        self::assertSame(1, substr_count($card, 'Zaplatit do'));
        self::assertStringContainsString(
            'Zaplatit do: 05. 06. 2099',
            $this->single(
                $xpath,
                '//div[@id="dashboardPayment"]//div[@class="payment"][contains(., "150 Kč")]',
            )->textContent,
        );
    }

    public function testPaymentsHaveNoPurposeWithoutPaidProgrammes(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTypedTestEvent($app, 'default', 'default-without-purpose');
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $this->createFinancesPayment($app, $event, PaymentStatus::Paid, '450', participant: $participant);
        $this->getService($app, PaymentService::class)->createAndPersistNewOrderPayment(
            $participant,
            150,
            'Climbing',
            DateTimeUtils::getDateTime('+3 days'),
        );

        $xpath = $this->requestDashboard($participant->getUserButNotNull(), $event);

        $card = $this->single($xpath, '//div[@id="dashboardPayment"]')->textContent;
        self::assertStringContainsString('450 Kč', $card);
        self::assertStringNotContainsString('Účel platby', $card);
        self::assertStringNotContainsString('Zaplatit do', $card);
    }

    private function assertInDataCard(DOMXPath $xpath, DOMElement $element): void
    {
        $card = $this->single($xpath, 'ancestor::div[' . self::CARD . '][1]', $element);
        self::assertSame('dashboardDetails', $card->getAttribute('id'));
    }

    /**
     * @param non-empty-string $hrefEnd
     */
    private function assertLockInDataCard(DOMXPath $xpath, string $hrefEnd): void
    {
        $lockLink = $this->single($xpath, self::LOCK_LINK);
        self::assertStringEndsWith($hrefEnd, $lockLink->getAttribute('href'));
        $this->assertInDataCard($xpath, $lockLink);
    }

    private function renderDashboard(string $role, UserStatus $status): DOMXPath
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $user = $this->createParticipantUser($app, $event, $role, $status);

        return $this->requestDashboard($user, $event);
    }

    private function requestDashboard(User $user, Event $event): DOMXPath
    {
        $_SESSION['user'] = ['id' => $user->id];
        $app = $this->getTestApp(false);

        $response = $app->handle($this->createRequest('/v2/event/' . $event->slug . '/participant/dashboard'));
        self::assertSame(200, $response->getStatusCode());

        $html = (string) $response->getBody();
        if ($html === '') {
            self::fail('dashboard rendered an empty body');
        }

        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();

        return new DOMXPath($document);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createParticipantUser(App $app, Event $event, string $role, UserStatus $status): User
    {
        $userService = $this->getService($app, UserService::class);
        $user = $userService->registerEmailUser('dashboard-cards-' . uniqid('', true) . '@example.com', $event);
        $userService->createParticipantSetRole($user, $role);

        $user->status = $status;
        $this->getService($app, UserRepository::class)->persist($user);

        return $user;
    }

    private function single(DOMXPath $xpath, string $expression, ?DOMElement $context = null): DOMElement
    {
        $nodes = $xpath->query($expression, $context);
        self::assertNotFalse($nodes);
        self::assertCount(1, $nodes, $expression);
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);

        return $node;
    }

    private function countNodes(DOMXPath $xpath, string $expression, ?DOMElement $context = null): int
    {
        $nodes = $xpath->query($expression, $context);
        self::assertNotFalse($nodes);

        return $nodes->length;
    }
}
