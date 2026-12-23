<?php

declare(strict_types=1);

namespace Tests\Postgres;

use LeanMapper\Connection;
use LogicException;
use Tests\AppTestCase;

/**
 * Runs on the PostgreSQL server from TEST_POSTGRES_*, every test in its own copy of a migrated database.
 */
abstract class PostgresTestCase extends AppTestCase
{
    private const array SERVER_VARIABLES = [
        'TEST_POSTGRES_HOST',
        'TEST_POSTGRES_USER',
        'TEST_POSTGRES_PASSWORD',
    ];

    private static ?PostgresServer $server = null;
    private static ?string $templateDatabase = null;

    private ?string $database = null;

    protected function setUp(): void
    {
        parent::setUp();

        $missing = array_filter(
            self::SERVER_VARIABLES,
            static fn (string $name): bool => in_array(getenv($name), [false, ''], true),
        );
        if ($missing !== []) {
            self::fail(
                'The Postgres suite needs a throwaway PostgreSQL server, see README.md. Not set: '
                . implode(', ', $missing),
            );
        }
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->dropTestDatabase();
        }
    }

    protected function selectDatabase(): void
    {
        $server = self::server();
        $this->setEnv('DB_TYPE', 'postgresql');
        $this->setEnv('DATABASE_HOST', $server->host);
        $this->setEnv('POSTGRES_USER', $server->user);
        $this->setEnv('POSTGRES_PASSWORD', $server->password);
        $this->setEnv('POSTGRES_DB', $this->database ?? '');
    }

    protected function isDatabaseProvided(string $runTempPath): bool
    {
        return $this->database !== null;
    }

    protected function provideCleanDatabase(string $runTempPath): void
    {
        $this->dropTestDatabase();
        $this->database = self::server()->createDatabase($this->provideTemplateDatabase());
        $this->setEnv('POSTGRES_DB', $this->database);
    }

    protected function assertTestConnection(Connection $connection): void
    {
        $database = $connection->getConfig('driver') === 'postgre'
            ? $connection->fetchSingle('SELECT current_database()')
            : null;
        if (is_string($database) === false || $database !== $this->database) {
            throw new LogicException(
                'Postgres tests must run on the database created for the test, refusing to touch another one.',
            );
        }
    }

    protected function assertTestMigrationTarget(): void
    {
        if (
            $_ENV['DB_TYPE'] !== 'postgresql'
            || $_ENV['DATABASE_HOST'] !== self::server()->host
            || is_string($_ENV['POSTGRES_DB']) === false
            || self::server()->isOwnDatabase($_ENV['POSTGRES_DB']) === false
        ) {
            throw new LogicException(
                'Test migrations must run on a database this run created, refusing to migrate another one.',
            );
        }
    }

    protected function connectToTestDatabase(): Connection
    {
        return self::server()->connectTo(
            $this->database ?? throw new LogicException('getTestApp() creates the database, call it first'),
        );
    }

    protected static function server(): PostgresServer
    {
        if (self::$server === null) {
            $server = new PostgresServer(...array_map(
                static fn (string $name): string => (string)getenv($name),
                self::SERVER_VARIABLES,
            ));
            register_shutdown_function($server->dropAllDatabases(...));
            self::$server = $server;
        }

        return self::$server;
    }

    private function provideTemplateDatabase(): string
    {
        if (self::$templateDatabase === null) {
            $database = self::server()->createDatabase();
            $this->setEnv('POSTGRES_DB', $database);
            $this->runPhinx(['command' => 'migrate']);
            // phinx keeps its connection in a reference cycle, and a database in use cannot be a template
            gc_collect_cycles();
            self::$templateDatabase = $database;
        }

        return self::$templateDatabase;
    }

    private function dropTestDatabase(): void
    {
        if ($this->database !== null) {
            self::server()->dropDatabase($this->database);
            $this->database = null;
        }
    }
}
