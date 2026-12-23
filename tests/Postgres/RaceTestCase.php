<?php

declare(strict_types=1);

namespace Tests\Postgres;

use Closure;
use LeanMapper\Connection;
use Psr\Container\ContainerInterface;
use Slim\App;

abstract class RaceTestCase extends PostgresTestCase
{
    private const int TIMEOUT_SECONDS = 20;
    private const int POLL_INTERVAL_MICROSECONDS = 5_000;

    /**
     * Runs each action in a process of its own while this process holds the row lock, and releases it when all
     * of them wait for a lock. An action starts after the one before it waits, so PostgreSQL gives the lock to
     * them in the given order.
     *
     * The actions must load their entities themselves: one loaded here would use the connection of this process.
     *
     * @param App<ContainerInterface> $app
     * @param Closure(App<ContainerInterface>): ?string ...$actions
     * @return list<WorkerOutcome>
     */
    protected function raceBehindRowLock(App $app, string $table, int $id, Closure ...$actions): array
    {
        // it reconnects on the next query, so an entity that gets into a worker anyway opens a new connection there
        $this->getService($app, Connection::class)->disconnect();

        $deadline = microtime(true) + self::TIMEOUT_SECONDS;
        $workers = [];
        $holder = $this->connectToTestDatabase();
        try {
            $holder->begin();
            $holder->query('SELECT id FROM %n WHERE id = %i FOR UPDATE', $table, $id);

            foreach ($actions as $action) {
                $worker = $this->startWorker($action);
                $workers[] = $worker;
                $this->waitUntilBlocked($worker, $deadline);
            }

            $holder->commit();

            $outcomes = array_map(
                static fn (Worker $worker): WorkerOutcome => $worker->readOutcome($deadline),
                $workers,
            );
        } finally {
            array_map(static fn (Worker $worker) => $worker->stop(), $workers);
            $holder->disconnect();
        }

        foreach ($outcomes as $outcome) {
            self::assertNull($outcome->error);
        }

        return $outcomes;
    }

    /**
     * @param Closure(App<ContainerInterface>): ?string $action
     */
    private function startWorker(Closure $action): Worker
    {
        return Worker::start(function (Closure $reportBackendPid) use ($action): ?string {
            $app = $this->getTestApp(false);
            $connection = $this->getService($app, Connection::class);
            $backendPid = $connection->fetchSingle('SELECT pg_backend_pid()');
            self::assertIsInt($backendPid);
            $reportBackendPid($backendPid);

            try {
                return $action($app);
            } finally {
                $connection->disconnect();
            }
        });
    }

    private function waitUntilBlocked(Worker $worker, float $deadline): void
    {
        $backendPid = $worker->readBackendPid($deadline);
        while (self::server()->isWaitingForLock($backendPid) === false) {
            if ($worker->hasFinished()) {
                self::fail(
                    'No race: a worker finished without waiting for a lock, with '
                    . json_encode($worker->readOutcome($deadline), JSON_THROW_ON_ERROR),
                );
            }
            if (microtime(true) > $deadline) {
                self::fail('No race: a worker neither waited for a lock nor finished in time');
            }
            usleep(self::POLL_INTERVAL_MICROSECONDS);
        }
    }
}
