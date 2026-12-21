<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Participant\Participant;
use LeanMapper\Connection;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class DealAdminTest extends AppTestCase
{
    public function testAdminPageListsTheDealOfTheRoleWithStatusLinkAndButton(): void
    {
        $app = $this->getTestApp();
        $event = $this->openOffer($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'deal-admin');
        $app = $this->loginAdminForEvent($app, $event);

        $body = $this->fetchMendPage($app, $event, $ist);

        self::assertStringContainsString('Bezpečný skauting', $body);
        self::assertStringContainsString('❌', $body);
        self::assertStringContainsString($this->setDealAsDoneUrl($app, $event, $ist, 'sfh'), $body);
        self::assertStringContainsString('#token=', $body);
        self::assertStringContainsString($this->translate($app, 'mend-admin.dealLink'), $body);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $this->fetchTextColumn($app, $ist, 'token'));
    }

    public function testAdminPageOfAGuestListsNoDeal(): void
    {
        $app = $this->getTestApp();
        $event = $this->openOffer($app);
        $guest = $this->createParticipantWithRole($app->getContainer(), 'guest', $event);
        $app = $this->loginAdminForEvent($app, $event);

        $body = $this->fetchMendPage($app, $event, $guest);

        self::assertStringNotContainsString('/setDealAsDone/', $body);
        self::assertStringNotContainsString('#token=', $body);
    }

    public function testAdminPageAfterTheEndDayKeepsStatusAndButtonButNoLink(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->mutateEventForTest(
            $app->getContainer(),
            $event,
            ['endDay' => DateTimeUtils::getDateTime('yesterday')],
        );
        $ist = $this->createPaidIstOnEvent($app, $event, 'deal-admin-closed');
        $app = $this->loginAdminForEvent($app, $event);

        $body = $this->fetchMendPage($app, $event, $ist);

        self::assertStringContainsString('❌', $body);
        self::assertStringContainsString($this->setDealAsDoneUrl($app, $event, $ist, 'sfh'), $body);
        self::assertStringNotContainsString('#token=', $body);
        self::assertSame(0, $this->countRows($app, $ist));
    }

    public function testMarkAsDoneWritesByAdminAndGivesAToken(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'deal-admin-mark');
        $app = $this->loginAdminForEvent($app, $event);

        $response = $app->handle(
            $this->createRequest($this->setDealAsDoneUrl($app, $event, $ist, 'sfh'), 'POST'),
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertSame(
            $this->urlFor($app, 'admin-mend-participant', $event, ['participantId' => (string)$ist->id]),
            $response->getHeaderLine('Location'),
        );
        self::assertTrue((bool)$this->fetchColumn($app, $ist, 'is_done'));
        self::assertSame('by admin', $this->fetchTextColumn($app, $ist, 'data'));
        self::assertNotNull($this->fetchColumn($app, $ist, 'done_at'));
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $this->fetchTextColumn($app, $ist, 'token'));
    }

    public function testMarkAsDoneLeavesADoneDealAsItIs(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'deal-admin-done');
        $this->getService($app, Connection::class)->query(
            'INSERT INTO deal (slug, is_done, done_at, url_address, data, token, participant_id, created_at,'
            . ' updated_at) VALUES (%s, %b, %s, %s, %s, %s, %i, %s, %s)',
            'sfh',
            true,
            '2027-05-01 10:00:00',
            '',
            '',
            str_repeat('c', 64),
            $ist->id,
            '2026-01-01 00:00:00',
            '2026-01-01 00:00:00',
        );
        $app = $this->loginAdminForEvent($app, $event);

        $response = $app->handle(
            $this->createRequest($this->setDealAsDoneUrl($app, $event, $ist, 'sfh'), 'POST'),
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('', $this->fetchTextColumn($app, $ist, 'data'));
        self::assertSame('2027-05-01 10:00:00', substr($this->fetchTextColumn($app, $ist, 'done_at'), 0, 19));
    }

    public function testMarkAsDoneRefusesAnUnknownSlug(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'deal-admin-nonsense');
        $app = $this->loginAdminForEvent($app, $event);

        $response = $app->handle($this->createRequest($this->setDealAsDoneUrl($app, $event, $ist, 'nonsense'), 'POST'));

        $this->assertRedirectedToLanding($app, $event, $response);
        self::assertContains($this->translate($app, 'flash.warning.dealUnknown'), $this->flashed($app));
        self::assertSame(0, $this->countRows($app, $ist));
    }

    public function testMarkAsDoneRefusesASlugTheRoleDoesNotHave(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $guest = $this->createParticipantWithRole($app->getContainer(), 'guest', $event);
        $app = $this->loginAdminForEvent($app, $event);

        $response = $app->handle($this->createRequest($this->setDealAsDoneUrl($app, $event, $guest, 'sfh'), 'POST'));

        $this->assertRedirectedToLanding($app, $event, $response);
        self::assertContains($this->translate($app, 'flash.warning.dealUnknown'), $this->flashed($app));
        self::assertSame(0, $this->countRows($app, $guest));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function openOffer(App $app): Event
    {
        $event = $this->getNavigamusTestEvent($app);
        $this->mutateEventForTest(
            $app->getContainer(),
            $event,
            ['endDay' => DateTimeUtils::getDateTime('+10 days')],
        );

        return $event;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function fetchMendPage(App $app, Event $event, Participant $participant): string
    {
        $response = $app->handle($this->createRequest(
            $this->urlFor($app, 'admin-mend-participant', $event, ['participantId' => (string)$participant->id]),
        ));
        self::assertSame(200, $response->getStatusCode());

        return (string)$response->getBody();
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function setDealAsDoneUrl(App $app, Event $event, Participant $participant, string $slug): string
    {
        return $this->urlFor(
            $app,
            'admin-set-deal-as-done',
            $event,
            ['participantId' => (string)$participant->id, 'dealSlug' => $slug],
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function countRows(App $app, Participant $participant): int
    {
        $count = $this->getService($app, Connection::class)
            ->fetchSingle('SELECT COUNT(*) FROM deal WHERE participant_id = %i', $participant->id);
        self::assertIsInt($count);

        return $count;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function fetchColumn(App $app, Participant $participant, string $column): mixed
    {
        return $this->getService($app, Connection::class)
            ->fetchSingle('SELECT %n FROM deal WHERE participant_id = %i', $column, $participant->id);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function fetchTextColumn(App $app, Participant $participant, string $column): string
    {
        $value = $this->fetchColumn($app, $participant, $column);
        self::assertIsString($value);

        return $value;
    }
}
