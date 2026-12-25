<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Event\Event;
use kissj\Event\EventRepository;
use LeanMapper\Connection;
use Tests\AppTestCase;

class ProgrammeCapacityMigrationTest extends AppTestCase
{
    private const string PREVIOUS_MIGRATION_VERSION = '20261224100000';

    public function testMigrationClearsTheCapacityOfProgrammesInSectionsThatAreNotRequired(): void
    {
        $app = $this->getTestApp();
        $connection = $this->getService($app, Connection::class);
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));

        $this->runPhinx(['command' => 'rollback', '--target' => self::PREVIOUS_MIGRATION_VERSION]);
        $inRequired = $this->insertProgramme($connection, $event, $this->insertSection($connection, $event, 1));
        $notRequiredSectionId = $this->insertSection($connection, $event, 0);
        $inNotRequired = $this->insertProgramme($connection, $event, $notRequiredSectionId);
        $autoenrolled = $this->insertProgramme($connection, $event, $notRequiredSectionId, 1);
        $schemaBefore = $this->fetchIndexesAndForeignKeys($connection);

        $this->runPhinx(['command' => 'migrate']);

        self::assertSame(7, $this->fetchCapacity($connection, $inRequired));
        self::assertNull($this->fetchCapacity($connection, $inNotRequired));
        self::assertSame(7, $this->fetchCapacity($connection, $autoenrolled));
        self::assertTrue($this->isCapacityNullable($connection));
        self::assertSame($schemaBefore, $this->fetchIndexesAndForeignKeys($connection));
    }

    public function testRollbackTurnsAnEmptyCapacityIntoZero(): void
    {
        $app = $this->getTestApp();
        $connection = $this->getService($app, Connection::class);
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));

        $this->runPhinx(['command' => 'rollback', '--target' => self::PREVIOUS_MIGRATION_VERSION]);
        $inRequired = $this->insertProgramme($connection, $event, $this->insertSection($connection, $event, 1));
        $inNotRequired = $this->insertProgramme($connection, $event, $this->insertSection($connection, $event, 0));
        $this->runPhinx(['command' => 'migrate']);
        $schemaBefore = $this->fetchIndexesAndForeignKeys($connection);

        $this->runPhinx(['command' => 'rollback', '--target' => self::PREVIOUS_MIGRATION_VERSION]);

        self::assertSame(7, $this->fetchCapacity($connection, $inRequired));
        self::assertSame(0, $this->fetchCapacity($connection, $inNotRequired));
        self::assertFalse($this->isCapacityNullable($connection));
        self::assertSame($schemaBefore, $this->fetchIndexesAndForeignKeys($connection));
    }

    private function insertSection(Connection $connection, Event $event, int $isRequired): int
    {
        $connection->query(
            'INSERT INTO programme_section (event_id, name, is_required, sort_order, created_at, updated_at)'
            . " VALUES (%i, %s, %i, 0, '2027-01-01 00:00', '2027-01-01 00:00')",
            $event->id,
            'required ' . $isRequired,
            $isRequired,
        );

        return $connection->getInsertId();
    }

    private function insertProgramme(
        Connection $connection,
        Event $event,
        int $sectionId,
        int $isAutoenrolled = 0,
    ): int {
        $connection->query(
            'INSERT INTO programme (name, description, start, "end", capacity, is_autoenrolled,'
            . ' section_id, roles, event_id, created_at, updated_at) VALUES'
            . " ('limited', 'limited', '2027-06-05 10:00', '2027-06-05 12:00', 7, %i,"
            . " %i, ',ist,', %i, '2027-01-01 00:00', '2027-01-01 00:00')",
            $isAutoenrolled,
            $sectionId,
            $event->id,
        );

        return $connection->getInsertId();
    }

    private function fetchCapacity(Connection $connection, int $programmeId): mixed
    {
        return $connection->fetchSingle('SELECT capacity FROM programme WHERE id = %i', $programmeId);
    }

    private function isCapacityNullable(Connection $connection): bool
    {
        return $connection->getDatabaseInfo()->getTable('programme')->getColumn('capacity')->isNullable();
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchIndexesAndForeignKeys(Connection $connection): array
    {
        return [
            'indexes' => $connection->fetchPairs(
                "SELECT name, sql FROM sqlite_master WHERE type = 'index' AND tbl_name = 'programme' ORDER BY name",
            ),
            'references' => $connection->fetchPairs(
                'SELECT "from", "table" FROM pragma_foreign_key_list(\'programme\') ORDER BY "from"',
            ),
            'referencedBy' => $connection->fetchPairs(
                'SELECT m.name, f."table" FROM sqlite_master m, pragma_foreign_key_list(m.name) f'
                . " WHERE m.type = 'table' AND f.\"from\" = 'programme_id' ORDER BY m.name",
            ),
        ];
    }
}
