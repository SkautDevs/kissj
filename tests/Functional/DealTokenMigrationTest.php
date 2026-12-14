<?php

declare(strict_types=1);

namespace Tests\Functional;

use Closure;
use Dibi\UniqueConstraintViolationException;
use kissj\Participant\ParticipantRepository;
use LeanMapper\Connection;
use RuntimeException;
use Tests\AppTestCase;

class DealTokenMigrationTest extends AppTestCase
{
    private const string PREVIOUS_MIGRATION_VERSION = '20261209000000';

    public function testMigrationAddsTheTokenAndBothUniqueIndexes(): void
    {
        $app = $this->getTestApp();
        $connection = $this->getService($app, Connection::class);
        $first = $this->createParticipantWithRole($app->getContainer(), 'ist');
        $second = $this->createParticipantWithRole($app->getContainer(), 'ist');
        $this->runPhinx(['command' => 'rollback', '--target' => self::PREVIOUS_MIGRATION_VERSION]);
        $this->insertDeal($connection, $first->id, 'sfh', true, '2027-01-01 10:00:00', 'by admin');

        $this->runPhinx(['command' => 'migrate']);

        $row = $connection->fetch('SELECT * FROM deal WHERE participant_id = %i', $first->id);
        self::assertNotNull($row);
        self::assertSame('sfh', $row['slug']);
        self::assertEquals(true, $row['is_done']);
        self::assertSame('2027-01-01 10:00:00', $row['done_at']);
        self::assertSame('https://old.example/', $row['url_address']);
        self::assertSame('by admin', $row['data']);
        self::assertNull($row['token']);

        $this->insertDeal($connection, $second->id, 'sfh', false, null, '');

        self::assertTrue($this->isRefusedAsDuplicate(
            fn () => $this->insertDeal($connection, $first->id, 'sfh', false, null, ''),
        ));

        $connection->query('UPDATE deal SET token = %s WHERE participant_id = %i', 'same-token', $first->id);
        self::assertTrue($this->isRefusedAsDuplicate(
            fn () => $connection->query(
                'UPDATE deal SET token = %s WHERE participant_id = %i',
                'same-token',
                $second->id,
            ),
        ));

        $connection->query('UPDATE deal SET token = NULL');
        self::assertSame(2, $connection->fetchSingle('SELECT COUNT(*) FROM deal WHERE token IS NULL'));
    }

    public function testMigrationStopsOnTwoRowsForOnePersonAndOneSlug(): void
    {
        $app = $this->getTestApp();
        $connection = $this->getService($app, Connection::class);
        $participant = $this->createParticipantWithRole($app->getContainer(), 'ist');
        $this->runPhinx(['command' => 'rollback', '--target' => self::PREVIOUS_MIGRATION_VERSION]);
        $this->insertDeal($connection, $participant->id, 'sfh', false, null, '');
        $this->insertDeal($connection, $participant->id, 'sfh', true, null, '');

        try {
            $this->runPhinx(['command' => 'migrate']);
            self::fail('Migration should refuse two rows for one participant and slug');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString(
                'more than one deal row for a participant and a slug',
                $exception->getMessage(),
            );
        }

        self::assertSame(2, $connection->fetchSingle('SELECT COUNT(*) FROM deal'));
        self::assertSame(
            0,
            $connection->fetchSingle("SELECT COUNT(*) FROM pragma_table_info('deal') WHERE name = 'token'"),
        );
    }

    public function testDeletingAParticipantDeletesTheirDeals(): void
    {
        $app = $this->getTestApp();
        $connection = $this->getService($app, Connection::class);
        $participant = $this->createParticipantWithRole($app->getContainer(), 'ist');
        $this->runPhinx(['command' => 'rollback', '--target' => self::PREVIOUS_MIGRATION_VERSION]);
        $this->insertDeal($connection, $participant->id, 'sfh', false, null, '');
        $this->runPhinx(['command' => 'migrate']);

        $this->getService($app, ParticipantRepository::class)->delete($participant);

        self::assertSame(0, $connection->fetchSingle('SELECT COUNT(*) FROM deal'));
    }

    private function isRefusedAsDuplicate(Closure $write): bool
    {
        try {
            $write();
        } catch (UniqueConstraintViolationException) {
            return true;
        }

        return false;
    }

    private function insertDeal(
        Connection $connection,
        int $participantId,
        string $slug,
        bool $isDone,
        ?string $doneAt,
        string $data,
    ): void {
        $connection->query(
            'INSERT INTO deal (slug, is_done, done_at, url_address, data, participant_id, created_at, updated_at)'
            . ' VALUES (%s, %b, %sN, %s, %s, %i, %s, %s)',
            $slug,
            $isDone,
            $doneAt,
            'https://old.example/',
            $data,
            $participantId,
            '2027-01-01 00:00:00',
            '2027-01-01 00:00:00',
        );
    }
}
