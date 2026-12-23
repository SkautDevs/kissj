<?php

declare(strict_types=1);

namespace Tests\Postgres;

use Closure;
use JsonException;
use kissj\Authorization\RefusalException;
use RuntimeException;
use Throwable;

/**
 * One forked process that runs one action and sends back its outcome.
 *
 * The child always ends by SIGKILL: a normal exit would run the shutdown functions of PHPUnit and close the
 * database connections inherited from the parent, which the parent still uses.
 */
class Worker
{
    // stops a child whose parent died, no test waits this long
    private const int CHILD_LIFETIME_SECONDS = 60;

    private bool $isReaped = false;

    /**
     * @param resource $socket
     */
    private function __construct(
        private readonly int $processId,
        private $socket,
    ) {
    }

    /**
     * @param Closure(Closure(int): void): ?string $action gets a callback that reports its database backend pid
     */
    public static function start(Closure $action): self
    {
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
        if ($sockets === false) {
            throw new RuntimeException('stream_socket_pair failed');
        }

        $processId = pcntl_fork();
        if ($processId === -1) {
            throw new RuntimeException('pcntl_fork failed');
        }

        if ($processId === 0) {
            self::runAndDie($action, $sockets[1]);
        }

        fclose($sockets[1]);

        return new self($processId, $sockets[0]);
    }

    public function readBackendPid(float $deadline): int
    {
        $message = $this->read($deadline);

        return is_int($message['backendPid'] ?? null)
            ? $message['backendPid']
            : throw new RuntimeException('Worker failed to start: ' . json_encode($message, JSON_THROW_ON_ERROR));
    }

    public function readOutcome(float $deadline): WorkerOutcome
    {
        $message = $this->read($deadline);
        $field = static fn (string $name): ?string => is_string($message[$name] ?? null) ? $message[$name] : null;

        return new WorkerOutcome($field('value'), $field('refusal'), $field('error'));
    }

    public function hasFinished(): bool
    {
        $read = [$this->socket];
        $write = null;
        $except = null;

        return stream_select($read, $write, $except, 0) === 1;
    }

    public function stop(): void
    {
        if ($this->isReaped) {
            return;
        }

        posix_kill($this->processId, SIGKILL);
        pcntl_waitpid($this->processId, $status);
        fclose($this->socket);
        $this->isReaped = true;
    }

    /**
     * @param Closure(Closure(int): void): ?string $action
     * @param resource $socket
     */
    private static function runAndDie(Closure $action, $socket): never
    {
        pcntl_signal(SIGALRM, SIG_DFL);
        pcntl_alarm(self::CHILD_LIFETIME_SECONDS);

        try {
            $value = $action(static function (int $backendPid) use ($socket): void {
                self::send($socket, ['backendPid' => $backendPid]);
            });
            self::send($socket, ['value' => $value]);
        } catch (RefusalException $exception) {
            self::send($socket, ['refusal' => $exception->refusal->reason->code()]);
        } catch (Throwable $exception) {
            self::send($socket, ['error' => $exception::class . ': ' . $exception->getMessage()]);
        } finally {
            posix_kill((int)getmypid(), SIGKILL);
        }

        exit(1);
    }

    /**
     * @param resource $socket
     * @param array<string, int|string|null> $message
     */
    private static function send($socket, array $message): void
    {
        fwrite($socket, json_encode($message, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
    }

    /**
     * @return array<mixed>
     * @throws JsonException
     */
    private function read(float $deadline): array
    {
        $remaining = max(0.001, $deadline - microtime(true));
        stream_set_timeout($this->socket, (int)$remaining, (int)(fmod($remaining, 1) * 1_000_000));
        $line = fgets($this->socket);
        if ($line === false) {
            throw new RuntimeException('Worker sent nothing in time or died');
        }

        $message = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

        return is_array($message) ? $message : throw new RuntimeException('Worker sent an unknown message');
    }
}
