<?php

declare(strict_types=1);

namespace Tests\Functional;

use Dibi\UniqueConstraintViolationException;
use kissj\Participant\ParticipantRepository;
use LeanMapper\Connection;
use Tests\AppTestCase;

class DeviceLoginTokenMigrationTest extends AppTestCase
{
    private const string PREVIOUS_MIGRATION_VERSION = '20261214000000';

    public function testRollbackDropsTheTableAndMigrateCreatesItWithAUniqueTokenHash(): void
    {
        $app = $this->getTestApp();
        $connection = $this->getService($app, Connection::class);
        $participant = $this->createParticipantWithRole($app->getContainer(), 'ist');

        $this->runPhinx(['command' => 'rollback', '--target' => self::PREVIOUS_MIGRATION_VERSION]);
        self::assertSame(0, $this->countTables($connection));

        $this->runPhinx(['command' => 'migrate']);
        self::assertSame(1, $this->countTables($connection));

        $this->insertToken($connection, $participant->id, 'first-hash');
        $this->insertToken($connection, $participant->id, 'second-hash');
        self::assertNull(
            $connection->fetchSingle('SELECT used_at FROM device_login_token WHERE token_hash = %s', 'first-hash'),
        );

        $this->expectException(UniqueConstraintViolationException::class);
        $this->insertToken($connection, $participant->id, 'first-hash');
    }

    public function testDeletingAParticipantDeletesTheirTokens(): void
    {
        $app = $this->getTestApp();
        $connection = $this->getService($app, Connection::class);
        $participant = $this->createParticipantWithRole($app->getContainer(), 'ist');
        $this->insertToken($connection, $participant->id, 'hash');

        $this->getService($app, ParticipantRepository::class)->delete($participant);

        self::assertSame(0, $connection->fetchSingle('SELECT COUNT(*) FROM device_login_token'));
    }

    private function countTables(Connection $connection): mixed
    {
        return $connection->fetchSingle(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = %s",
            'device_login_token',
        );
    }

    private function insertToken(Connection $connection, int $participantId, string $tokenHash): void
    {
        $connection->query(
            'INSERT INTO device_login_token (participant_id, token_hash, expires_at, created_at, updated_at)'
            . ' VALUES (%i, %s, %s, %s, %s)',
            $participantId,
            $tokenHash,
            '2027-01-01 00:05:00',
            '2027-01-01 00:00:00',
            '2027-01-01 00:00:00',
        );
    }
}
