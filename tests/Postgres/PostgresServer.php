<?php

declare(strict_types=1);

namespace Tests\Postgres;

use LeanMapper\Connection;
use LogicException;

/**
 * The server from TEST_POSTGRES_*. It drops only the databases it created.
 */
class PostgresServer
{
    private const string DATABASE_PREFIX = 'kissj_test_';
    private const int CONNECT_TIMEOUT_SECONDS = 10;

    private readonly Connection $connection;

    /** @var list<string> */
    private array $databases = [];

    public function __construct(
        public readonly string $host,
        public readonly string $user,
        public readonly string $password,
    ) {
        $this->connection = $this->connect('postgres');
    }

    public function createDatabase(?string $template = null): string
    {
        $database = self::DATABASE_PREFIX . bin2hex(random_bytes(8));
        if ($template === null) {
            $this->connection->query('CREATE DATABASE %n', $database);
        } else {
            $this->connection->query('CREATE DATABASE %n TEMPLATE %n', $database, $template);
        }
        $this->databases[] = $database;

        return $database;
    }

    public function dropDatabase(string $database): void
    {
        if ($this->isOwnDatabase($database) === false) {
            throw new LogicException('Refusing to drop a database this run did not create: ' . $database);
        }

        $this->connection->query('DROP DATABASE IF EXISTS %n WITH (FORCE)', $database);
        $this->databases = array_values(array_diff($this->databases, [$database]));
    }

    public function dropAllDatabases(): void
    {
        array_map($this->dropDatabase(...), $this->databases);
    }

    public function isOwnDatabase(string $database): bool
    {
        return in_array($database, $this->databases, true);
    }

    public function connectTo(string $database): Connection
    {
        if ($this->isOwnDatabase($database) === false) {
            throw new LogicException('Refusing to open a database this run did not create: ' . $database);
        }

        return $this->connect($database);
    }

    public function isWaitingForLock(int $backendPid): bool
    {
        return $this->connection->fetchSingle(
            "SELECT COUNT(*) FROM pg_stat_activity WHERE pid = %i AND wait_event_type = 'Lock'"
            . ' AND cardinality(pg_blocking_pids(pid)) > 0',
            $backendPid,
        ) === 1;
    }

    private function connect(string $database): Connection
    {
        return new Connection([
            'driver' => 'postgre',
            'host' => $this->host,
            'username' => $this->user,
            'password' => $this->password,
            'database' => $database,
            'connect_timeout' => self::CONNECT_TIMEOUT_SECONDS,
        ]);
    }
}
