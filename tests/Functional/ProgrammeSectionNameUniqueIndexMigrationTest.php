<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Event\EventRepository;
use LeanMapper\Connection;
use RuntimeException;
use Tests\AppTestCase;

class ProgrammeSectionNameUniqueIndexMigrationTest extends AppTestCase
{
    private const string PREVIOUS_MIGRATION_VERSION = '20261204000000';

    public function testMigrationRefusesDuplicateSectionNamesAndNamesThem(): void
    {
        $app = $this->getTestApp();
        $connection = $this->getService($app, Connection::class);
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $this->runPhinx(['command' => 'rollback', '--target' => self::PREVIOUS_MIGRATION_VERSION]);
        $this->insertSection($connection, $event->id, 'Duplicated section');
        $this->insertSection($connection, $event->id, 'Duplicated section');

        try {
            $this->runPhinx(['command' => 'migrate']);
            self::fail('Migration should refuse duplicate section names');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString(
                'event ' . $event->id . ': "Duplicated section" x2',
                $exception->getMessage(),
            );
        }
    }

    public function testMigrationCreatesTheUniqueIndexWithoutDuplicates(): void
    {
        $app = $this->getTestApp();
        $connection = $this->getService($app, Connection::class);
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $this->runPhinx(['command' => 'rollback', '--target' => self::PREVIOUS_MIGRATION_VERSION]);
        $this->insertSection($connection, $event->id, 'First section');
        $this->insertSection($connection, $event->id, 'Second section');

        $this->runPhinx(['command' => 'migrate']);

        self::assertSame(
            1,
            $connection->fetchSingle(
                "SELECT COUNT(*) FROM sqlite_master WHERE type = 'index' AND name = %s",
                'programme_section_event_name_uidx',
            ),
        );
    }

    private function insertSection(Connection $connection, int $eventId, string $name): void
    {
        $connection->query(
            'INSERT INTO programme_section (event_id, name, is_exclusive, sort_order, created_at, updated_at)'
            . ' VALUES (%i, %s, 0, 0, %s, %s)',
            $eventId,
            $name,
            '2027-01-01 00:00:00',
            '2027-01-01 00:00:00',
        );
    }
}
