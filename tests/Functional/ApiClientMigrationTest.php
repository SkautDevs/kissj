<?php

declare(strict_types=1);

namespace Tests\Functional;

use Dibi\Row;
use kissj\Event\EventRepository;
use LeanMapper\Connection;
use RuntimeException;
use Tests\AppTestCase;

class ApiClientMigrationTest extends AppTestCase
{
    private const string PREVIOUS_MIGRATION_VERSION = '20261204000001';

    public function testMigrationCopiesEveryKeyIntoAClientAndDropsTheColumns(): void
    {
        $app = $this->getTestApp();
        $connection = $this->getService($app, Connection::class);
        $eventRepository = $this->getService($app, EventRepository::class);
        $event = $this->getTestSlugEvent($eventRepository);
        $otherEvent = $this->getSmallTestEvent($eventRepository);
        $this->runPhinx(['command' => 'rollback', '--target' => self::PREVIOUS_MIGRATION_VERSION]);
        $connection->query(
            'UPDATE event SET api_key_entry = %s, api_key_vendor = %s, api_key_vendor_health = %s,'
            . ' api_key_event = %s, api_key_deals = %s WHERE id = %i',
            'entry-key',
            'shared-scanner-key',
            'medical-key',
            'event-key',
            'deals-key',
            $event->id,
        );
        $connection->query(
            'UPDATE event SET api_key_entry = %s, api_key_vendor_health = %s WHERE id = %i',
            '',
            'shared-scanner-key',
            $otherEvent->id,
        );

        $this->runPhinx(['command' => 'migrate']);

        $rows = $connection->fetchAll(
            'SELECT event_id, client_type, key, valid_until FROM api_client ORDER BY event_id, client_type',
        );
        self::assertSame(
            [
                [$event->id, 'entry', 'entry-key', null],
                [$event->id, 'event', 'event-key', null],
                [$event->id, 'medical', 'medical-key', null],
                [$event->id, 'security', 'shared-scanner-key', null],
                [$otherEvent->id, 'medical', 'shared-scanner-key', null],
            ],
            array_map(static fn (Row $row): array => [
                $row['event_id'],
                $row['client_type'],
                $row['key'],
                $row['valid_until'],
            ], $rows),
        );
        $eventColumns = array_map(
            static fn (Row $column): mixed => $column['name'],
            $connection->fetchAll('PRAGMA table_info(event)'),
        );
        self::assertSame([], array_values(array_filter(
            $eventColumns,
            static fn (mixed $name): bool => is_string($name) && str_starts_with($name, 'api_key_'),
        )));
    }

    public function testMigrationDropsTheDealsKeyAndKeepsOneKeyForEntryAndSecurity(): void
    {
        $app = $this->getTestApp();
        $connection = $this->getService($app, Connection::class);
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $this->runPhinx(['command' => 'rollback', '--target' => self::PREVIOUS_MIGRATION_VERSION]);
        $connection->query(
            'UPDATE event SET api_key_entry = %s, api_key_vendor = %s, api_key_deals = %s WHERE id = %i',
            'legacy-key',
            'legacy-key',
            'legacy-key',
            $event->id,
        );

        $this->runPhinx(['command' => 'migrate']);

        $rows = $connection->fetchAll(
            'SELECT client_type, key FROM api_client WHERE event_id = %i ORDER BY client_type',
            $event->id,
        );
        self::assertSame(
            [['entry', 'legacy-key'], ['security', 'legacy-key']],
            array_map(static fn (Row $row): array => [$row['client_type'], $row['key']], $rows),
        );
    }

    public function testMigrationStopsOnAKeySharedByEventsWithoutNamingIt(): void
    {
        $app = $this->getTestApp();
        $connection = $this->getService($app, Connection::class);
        $eventRepository = $this->getService($app, EventRepository::class);
        $event = $this->getTestSlugEvent($eventRepository);
        $otherEvent = $this->getSmallTestEvent($eventRepository);
        $this->runPhinx(['command' => 'rollback', '--target' => self::PREVIOUS_MIGRATION_VERSION]);
        $connection->query(
            'UPDATE event SET api_key_vendor = %s WHERE id IN %in',
            'secret-shared-key',
            [$event->id, $otherEvent->id],
        );

        try {
            $this->runPhinx(['command' => 'migrate']);
            self::fail('Migration should refuse a key shared by events');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString(
                sprintf('api_key_vendor is shared by events %d, %d', $event->id, $otherEvent->id),
                $exception->getMessage(),
            );
            self::assertStringNotContainsString('secret-shared-key', $exception->getMessage());
        }
    }

    public function testRollbackCopiesTheClientsBackIntoTheColumns(): void
    {
        $app = $this->getTestApp();
        $connection = $this->getService($app, Connection::class);
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $validUntilByType = [
            'entry' => null,
            'security' => '2099-01-01 00:00:00',
            'medical' => null,
            'event' => '2020-01-01 00:00:00',
        ];
        $keyByType = [
            'entry' => 'entry-key',
            'security' => 'security-key',
            'medical' => 'medical-key',
            'event' => 'ended-key',
        ];
        foreach ($keyByType as $type => $key) {
            $connection->query(
                'INSERT INTO api_client (event_id, client_type, key, valid_until, created_at, updated_at)'
                . ' VALUES (%i, %s, %s, %sN, %s, %s)',
                $event->id,
                $type,
                $key,
                $validUntilByType[$type],
                '2027-01-01 00:00:00',
                '2027-01-01 00:00:00',
            );
        }

        $this->runPhinx(['command' => 'rollback', '--target' => self::PREVIOUS_MIGRATION_VERSION]);

        $row = $connection->fetch(
            'SELECT api_key_entry, api_key_vendor, api_key_vendor_health, api_key_event, api_key_deals'
            . ' FROM event WHERE id = %i',
            $event->id,
        );
        self::assertNotNull($row);
        self::assertSame(
            [
                'api_key_entry' => 'entry-key',
                'api_key_vendor' => 'security-key',
                'api_key_vendor_health' => 'medical-key',
                'api_key_event' => null,
                'api_key_deals' => null,
            ],
            $row->toArray(),
        );
        self::assertSame(
            0,
            $connection->fetchSingle("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'api_client'"),
        );
    }
}
