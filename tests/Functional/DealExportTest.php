<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Event\EventRepository;
use kissj\Export\ExportService;
use kissj\Participant\Participant;
use LeanMapper\Connection;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class DealExportTest extends AppTestCase
{
    public function testExportShowsPendingForARequiredDealWithoutARow(): void
    {
        $app = $this->getTestApp();
        $ist = $this->createPaidIstOnEvent($app, $this->getNavigamusTestEvent($app), 'deal-export');

        self::assertSame('sfh=pending', $this->formatDeals($app, $ist));
    }

    public function testExportShowsDoneWithTheDateAndByAdmin(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'deal-export-done');
        $this->insertRow($app, $ist, '2027-05-01 10:00:00', '');
        self::assertSame('sfh=done@2027-05-01', $this->formatDeals($app, $ist));

        $byAdmin = $this->createPaidIstOnEvent($app, $event, 'deal-export-admin');
        $this->insertRow($app, $byAdmin, '2027-05-02 10:00:00', 'by admin');
        self::assertSame('sfh=done@2027-05-02 by admin', $this->formatDeals($app, $byAdmin));
    }

    public function testExportShowsNothingForARoleWithoutDeals(): void
    {
        $app = $this->getTestApp();
        $guest = $this->createParticipantWithRole(
            $app->getContainer(),
            'guest',
            $this->getNavigamusTestEvent($app),
        );

        self::assertSame('', $this->formatDeals($app, $guest));
    }

    public function testExportStillPrintsAnExistingRowAtTheDefaultEventType(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $ist = $this->createParticipantWithRole($app->getContainer(), 'ist', $event);
        self::assertSame('', $this->formatDeals($app, $ist));

        $this->insertRow($app, $ist, null, '');

        self::assertSame('sfh=pending', $this->formatDeals($app, $ist));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function formatDeals(App $app, Participant $participant): string
    {
        return $this->getService($app, ExportService::class)
            ->formatDeals($this->getFreshParticipant($app, $participant));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function insertRow(App $app, Participant $participant, ?string $doneAt, string $data): void
    {
        $this->getService($app, Connection::class)->query(
            'INSERT INTO deal (slug, is_done, done_at, url_address, data, token, participant_id, created_at,'
            . ' updated_at) VALUES (%s, %b, %sN, %s, %s, %s, %i, %s, %s)',
            'sfh',
            $doneAt !== null,
            $doneAt,
            '',
            $data,
            bin2hex(random_bytes(32)),
            $participant->id,
            '2026-01-01 00:00:00',
            '2026-01-01 00:00:00',
        );
    }
}
