<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Application\DateTimeUtils;
use kissj\Deal\DealRepository;
use kissj\Deal\DealService;
use kissj\Participant\Participant;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class DealDashboardCardTest extends AppTestCase
{
    private const string TRAINING_ADDRESS = 'https://skautdevs.github.io/sfh-velke-akce/navigamus/#token=';

    public function testNavigamusIstSeesTheCardWithTheTrainingLink(): void
    {
        $app = $this->getTestApp();
        $this->setEndDay($app, '+10 days');
        $ist = $this->createPaidIstOnEvent($app, $this->getNavigamusTestEvent($app), 'deal-card');

        $body = $this->loadParticipantPageBody($ist, 'dashboard');

        self::assertStringContainsString(self::TRAINING_ADDRESS, $body);
        self::assertStringContainsString('&amp;api=https%3A%2F%2F', $body);
        self::assertStringContainsString('<h2>Bezpečný skauting</h2>', $body);
        self::assertStringContainsString('Před akcí si projdi trénink (Safe From Harm):', $body);
        self::assertStringContainsString('Spustit trénink', $body);
    }

    public function testDoneDealCongratulatesWithTheDateAndFoldsTheWayBackIn(): void
    {
        $app = $this->getTestApp();
        $this->setEndDay($app, '+10 days');
        $ist = $this->createPaidIstOnEvent($app, $this->getNavigamusTestEvent($app), 'deal-done');
        $this->getService($app, DealService::class)->obtainDeal($ist, 'sfh');
        $this->getService($app, DealService::class)->markAsDoneByAdmin($this->getFreshParticipant($app, $ist), 'sfh');

        $card = $this->loadDealsCard($ist);

        self::assertMatchesRegularExpression(
            '~Trénink splněn \d{2}\. \d{2}\. \d{4}, \d{2}:\d{2}:\d{2}, gratulujeme!~u',
            $card,
        );
        [$visible, $folded] = explode('<details>', $card);
        self::assertStringNotContainsString(self::TRAINING_ADDRESS, $visible);
        self::assertStringContainsString('<summary>Projít znovu</summary>', $folded);
        self::assertStringContainsString(self::TRAINING_ADDRESS, $folded);
        self::assertStringContainsString('Spustit trénink', $folded);
    }

    public function testDoneDealWithoutADateCongratulatesWithoutIt(): void
    {
        $app = $this->getTestApp();
        $this->setEndDay($app, '+10 days');
        $ist = $this->createPaidIstOnEvent($app, $this->getNavigamusTestEvent($app), 'deal-done-undated');
        $deal = $this->getService($app, DealService::class)->obtainDeal($ist, 'sfh');
        $deal->isDone = true;
        $deal->doneAt = null;
        $this->getService($app, DealRepository::class)->persist($deal);

        self::assertStringContainsString('Trénink splněn, gratulujeme!', $this->loadDealsCard($ist));
    }

    public function testNoCardForAGuestAndNoCardAfterTheEndDay(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->setEndDay($app, '+10 days');
        $guest = $this->createParticipantWithRole($app->getContainer(), 'guest', $event);

        self::assertStringNotContainsString('sfh-velke-akce', $this->loadParticipantPageBody($guest, 'dashboard'));

        $this->setEndDay($app, 'yesterday');
        $ist = $this->createPaidIstOnEvent($app, $event, 'deal-closed');

        self::assertStringNotContainsString('sfh-velke-akce', $this->loadParticipantPageBody($ist, 'dashboard'));
    }

    public function testEditDetailsPageWritesNoDealRow(): void
    {
        $app = $this->getTestApp();
        $this->setEndDay($app, '+10 days');
        $ist = $this->createParticipantWithRole($app->getContainer(), 'ist', $this->getNavigamusTestEvent($app));

        $this->loadParticipantPageBody($ist, 'showChangeDetails');

        self::assertNull($this->getService($app, DealRepository::class)->findOneForParticipant($ist, 'sfh'));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function setEndDay(App $app, string $day): void
    {
        $this->mutateEventForTest(
            $app->getContainer(),
            $this->getNavigamusTestEvent($app),
            ['endDay' => DateTimeUtils::getDateTime($day)],
        );
    }

    private function loadDealsCard(Participant $participant): string
    {
        $body = $this->loadParticipantPageBody($participant, 'dashboard');
        $card = explode('id="dashboardDeals"', $body, 2)[1] ?? self::fail('The dashboard has no training card');

        return explode('id="devicePairing"', $card, 2)[0];
    }

    private function loadParticipantPageBody(Participant $participant, string $page): string
    {
        $_SESSION['user'] = ['id' => $participant->getUserButNotNull()->id];
        session_write_close();

        $app = $this->getTestApp(false);
        $response = $app->handle(
            $this->createRequest('/v2/event/navigamus37/participant/' . $page)
                ->withHeader('X-Forwarded-Proto', 'https'),
        );

        self::assertSame(200, $response->getStatusCode());

        return (string)$response->getBody();
    }
}
