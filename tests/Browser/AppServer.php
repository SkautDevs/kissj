<?php

declare(strict_types=1);

namespace Tests\Browser;

use RuntimeException;

/** The application under PHP's built-in server, in a process of its own */
class AppServer
{
    private const int START_TIMEOUT_SECONDS = 30;
    private const array PASSED_ENVIRONMENT = ['PATH', 'REDIS_HOST', 'REDIS_PORT', 'REDIS_PASSWORD'];

    // the shell stops the server at the end of its input, which comes even when the test process dies
    private const string RUN_UNTIL_INPUT_ENDS = '"$@" & server=$!; read -r _; kill "$server"; wait "$server"';

    /** @var resource|null */
    private $process = null;

    /** @var resource|null */
    private $input = null;

    private function __construct(
        public readonly string $host,
        private readonly int $port,
        private readonly string $logPath,
    ) {
    }

    /**
     * @param string $host the address of this machine as the browser sees it
     * @param array<string, string> $environment
     */
    public static function start(string $host, string $databasePath, string $logPath, array $environment): self
    {
        $server = new self($host, self::findFreePort(), $logPath);
        $server->run([
            'DB_TYPE' => 'sqlite',
            'DATABASE_PATH' => $databasePath,
        ] + $environment);

        return $server;
    }

    public function url(string $path): string
    {
        return 'http://' . $this->host . ':' . $this->port . $path;
    }

    public function stop(): void
    {
        if ($this->input !== null) {
            fclose($this->input);
            $this->input = null;
        }
        if ($this->process !== null) {
            proc_close($this->process); // waits for the end of the process
            $this->process = null;
        }
    }

    public function readLog(): string
    {
        return (string)preg_replace('/^.* (Accepted|Closing)\n/m', '', (string)file_get_contents($this->logPath));
    }

    public static function waitForPort(string $host, int $port): bool
    {
        $deadline = microtime(true) + self::START_TIMEOUT_SECONDS;
        while (microtime(true) < $deadline) {
            $connection = @fsockopen($host, $port, timeout: 1);
            if ($connection !== false) {
                fclose($connection);

                return true;
            }
            usleep(10_000);
        }

        return false;
    }

    /**
     * @param array<string, string> $environment
     */
    private function run(array $environment): void
    {
        // the environment of the container names the database of the developer, so only the listed variables pass
        foreach (self::PASSED_ENVIRONMENT as $name) {
            $value = getenv($name);
            if ($value !== false) {
                $environment[$name] = $value;
            }
        }

        $log = fopen($this->logPath, 'wb');
        if ($log === false) {
            throw new RuntimeException('The log of the server cannot be written');
        }

        $process = proc_open(
            [
                'sh',
                '-c',
                self::RUN_UNTIL_INPUT_ENDS,
                'sh',
                PHP_BINARY,
                '-d',
                'variables_order=EGPCS',
                // the image turns it on, and it breaks the answers that the server sends without the router
                '-d',
                'zlib.output_compression=0',
                // the image sends the session cookie over HTTPS only, Chrome comes here over HTTP
                '-d',
                'session.cookie_secure=0',
                '-S',
                '0.0.0.0:' . $this->port,
                '-t',
                dirname(__DIR__, 2) . '/public',
                __DIR__ . '/router.php',
            ],
            [['pipe', 'r'], $log, $log],
            $pipes,
            null,
            $environment,
        );
        fclose($log);
        if ($process === false) {
            throw new RuntimeException('The server process did not start');
        }

        $this->process = $process;
        $this->input = $pipes[0];
        if (self::waitForPort('127.0.0.1', $this->port) === false) {
            $this->stop();

            throw new RuntimeException("The server does not answer:\n" . $this->readLog());
        }
    }

    private static function findFreePort(): int
    {
        $socket = stream_socket_server('tcp://0.0.0.0:0');
        $name = $socket === false ? false : stream_socket_get_name($socket, false);
        if ($socket === false || $name === false) {
            throw new RuntimeException('No free port for the server');
        }
        fclose($socket);

        return (int)substr((string)strrchr($name, ':'), 1);
    }
}
