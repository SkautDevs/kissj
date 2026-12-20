<?php

declare(strict_types=1);

namespace Tests\Functional;

use DOMDocument;
use DOMElement;
use DOMXPath;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Participant\Troop\TroopLeaderRepository;
use kissj\Participant\Troop\TroopParticipantRepository;
use kissj\User\User;
use kissj\User\UserRepository;
use kissj\User\UserService;
use kissj\User\UserStatus;
use LogicException;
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

    private function assertInDataCard(DOMXPath $xpath, DOMElement $element): void
    {
        $card = $this->single($xpath, 'ancestor::div[' . self::CARD . '][1]', $element);
        self::assertSame('dashboardDetails', $card->getAttribute('id'));
    }

    private function assertLockInDataCard(DOMXPath $xpath, string $hrefEnd): void
    {
        if ($hrefEnd === '') {
            throw new LogicException('Expected lock link ending must not be empty');
        }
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
