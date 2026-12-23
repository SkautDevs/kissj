<?php

declare(strict_types=1);

namespace Tests\Postgres;

use Dibi\UniqueConstraintViolationException;
use kissj\Event\EventRepository;
use kissj\Participant\ParticipantRepository;
use LeanMapper\Connection;
use Psr\Container\ContainerInterface;
use Slim\App;

class MigrationTest extends PostgresTestCase
{
    private const string MIGRATIONS_DIR = __DIR__ . '/../../src/Application/migrations';
    private const string VERSION_BEFORE_LOGIN_TOKEN = '20261214000000';

    public function testWholeChainRuns(): void
    {
        $connection = $this->getService($this->getTestApp(), Connection::class);
        $files = glob(self::MIGRATIONS_DIR . '/*.php');
        self::assertIsArray($files);
        self::assertNotSame([], $files);

        $versions = array_map(static fn (string $file): string => substr(basename($file), 0, 14), $files);

        self::assertSame(
            $versions,
            array_column($connection->fetchAll('SELECT version::text FROM phinx_log ORDER BY version'), 'version'),
        );
    }

    public function testLoginTokenMigrationRollsBackAndRunsAgain(): void
    {
        $app = $this->getTestApp();
        $connection = $this->getService($app, Connection::class);
        $this->assertLoginTokenTable($connection);

        $this->runPhinx(['command' => 'rollback', '--target' => self::VERSION_BEFORE_LOGIN_TOKEN]);
        self::assertNull($connection->fetchSingle("SELECT to_regclass('device_login_token')::text"));

        $this->runPhinx(['command' => 'migrate']);
        $this->assertLoginTokenTable($connection);
    }

    public function testLoginTokenHashIsUnique(): void
    {
        $app = $this->getTestApp();
        $participantId = $this->createIstId($app);
        $connection = $this->getService($app, Connection::class);
        $this->insertToken($connection, $participantId, 'same-hash');

        $this->expectException(UniqueConstraintViolationException::class);
        $this->insertToken($connection, $participantId, 'same-hash');
    }

    public function testDeletingAParticipantDeletesTheirLoginTokens(): void
    {
        $app = $this->getTestApp();
        $participantId = $this->createIstId($app);
        $connection = $this->getService($app, Connection::class);
        $this->insertToken($connection, $participantId, 'hash');

        $participantRepository = $this->getService($app, ParticipantRepository::class);
        $participantRepository->delete($participantRepository->get($participantId));

        self::assertSame(0, $connection->fetchSingle('SELECT COUNT(*) FROM device_login_token'));
    }

    private function assertLoginTokenTable(Connection $connection): void
    {
        self::assertSame(
            [
                'id' => 'integer not null',
                'participant_id' => 'integer not null',
                'token_hash' => 'character varying(64) not null',
                'expires_at' => 'timestamp with time zone not null',
                'used_at' => 'timestamp with time zone',
                'created_at' => 'timestamp with time zone not null',
                'updated_at' => 'timestamp with time zone not null',
            ],
            $connection->fetchPairs(
                'SELECT attname, format_type(atttypid, atttypmod)'
                . " || CASE WHEN attnotnull THEN ' not null' ELSE '' END"
                . " FROM pg_attribute WHERE attrelid = 'device_login_token'::regclass"
                . ' AND attnum > 0 AND NOT attisdropped ORDER BY attnum',
            ),
        );
        self::assertSame(
            [
                'device_login_token_participant_id_idx' => 'CREATE INDEX device_login_token_participant_id_idx'
                    . ' ON public.device_login_token USING btree (participant_id)',
                'device_login_token_pkey' => 'CREATE UNIQUE INDEX device_login_token_pkey'
                    . ' ON public.device_login_token USING btree (id)',
                'device_login_token_token_hash_idx' => 'CREATE UNIQUE INDEX device_login_token_token_hash_idx'
                    . ' ON public.device_login_token USING btree (token_hash)',
            ],
            $connection->fetchPairs(
                "SELECT indexname, indexdef FROM pg_indexes WHERE tablename = 'device_login_token' ORDER BY indexname",
            ),
        );
        self::assertSame(
            [
                'device_login_token_participant_id_fk'
                    => 'FOREIGN KEY (participant_id) REFERENCES participant(id) ON DELETE CASCADE',
            ],
            $connection->fetchPairs(
                'SELECT conname, pg_get_constraintdef(oid) FROM pg_constraint'
                . " WHERE conrelid = 'device_login_token'::regclass AND contype = 'f'",
            ),
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createIstId(App $app): int
    {
        $event = $this->getService($app, EventRepository::class)->getOneBy(['slug' => 'test-event-slug']);

        return $this->createPaidIstOnEvent($app, $event, 'Migration')->id;
    }

    private function insertToken(Connection $connection, int $participantId, string $tokenHash): void
    {
        $connection->query(
            'INSERT INTO device_login_token (participant_id, token_hash, expires_at, created_at, updated_at)'
            . ' VALUES (%i, %s, now(), now(), now())',
            $participantId,
            $tokenHash,
        );
    }
}
