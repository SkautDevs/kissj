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
    private const string VERSION_BEFORE_REQUIRED_SECTIONS = '20261223000000';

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

    public function testCapacityMigrationOpensProgrammesOfSectionsThatAreNotExclusive(): void
    {
        $app = $this->getTestApp();
        $connection = $this->getService($app, Connection::class);
        $eventId = $this->getService($app, EventRepository::class)->getOneBy(['slug' => 'test-event-slug'])->id;
        $this->runPhinx(['command' => 'rollback', '--target' => self::VERSION_BEFORE_REQUIRED_SECTIONS]);
        self::assertSame(['programme_section_is_exclusive_not_null'], $this->fetchSectionFlagConstraints($connection));
        $inExclusive = $this->insertProgrammeInSection($connection, $eventId, true);
        $inNotExclusive = $this->insertProgrammeInSection($connection, $eventId, false);

        $this->runPhinx(['command' => 'migrate']);

        self::assertSame(7, $this->fetchCapacity($connection, $inExclusive));
        self::assertNull($this->fetchCapacity($connection, $inNotExclusive));
        self::assertSame(['programme_section_is_required_not_null'], $this->fetchSectionFlagConstraints($connection));

        $this->runPhinx(['command' => 'rollback', '--target' => self::VERSION_BEFORE_REQUIRED_SECTIONS]);

        self::assertSame(7, $this->fetchCapacity($connection, $inExclusive));
        self::assertSame(0, $this->fetchCapacity($connection, $inNotExclusive));
        self::assertSame(['programme_section_is_exclusive_not_null'], $this->fetchSectionFlagConstraints($connection));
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

    private function insertProgrammeInSection(Connection $connection, int $eventId, bool $isExclusive): int
    {
        $sectionId = $connection->fetchSingle(
            'INSERT INTO programme_section (event_id, name, is_exclusive, sort_order, created_at, updated_at)'
            . ' VALUES (%i, %s, %b, 0, now(), now()) RETURNING id',
            $eventId,
            $isExclusive ? 'exclusive' : 'not exclusive',
            $isExclusive,
        );
        $programmeId = $connection->fetchSingle(
            'INSERT INTO programme (name, description, start, [end], capacity, is_autoenrolled,'
            . ' section_id, roles, event_id, created_at, updated_at)'
            . " VALUES ('limited', 'limited', '2027-06-05 10:00', '2027-06-05 12:00', 7, FALSE,"
            . " %i, ',ist,', %i, now(), now()) RETURNING id",
            $sectionId,
            $eventId,
        );
        self::assertIsInt($programmeId);

        return $programmeId;
    }

    private function fetchCapacity(Connection $connection, int $programmeId): mixed
    {
        return $connection->fetchSingle('SELECT capacity FROM programme WHERE id = %i', $programmeId);
    }

    /**
     * @return list<mixed>
     */
    private function fetchSectionFlagConstraints(Connection $connection): array
    {
        return array_column($connection->fetchAll(
            "SELECT conname FROM pg_constraint WHERE conrelid = 'programme_section'::regclass"
            . " AND conname LIKE 'programme_section_is_%'",
        ), 'conname');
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
