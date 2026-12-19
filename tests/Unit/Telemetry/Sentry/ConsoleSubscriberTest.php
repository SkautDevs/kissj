<?php

declare(strict_types=1);

namespace Tests\Unit\Telemetry\Sentry;

use kissj\Telemetry\Sentry\ConsoleSubscriber;
use PHPUnit\Framework\TestCase;
use Sentry\CheckIn;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\State\Hub;
use Sentry\State\HubInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

class ConsoleSubscriberTest extends TestCase
{
    private HubInterface $previousHub;

    protected function setUp(): void
    {
        $this->previousHub = SentrySdk::getCurrentHub();
    }

    protected function tearDown(): void
    {
        SentrySdk::setCurrentHub($this->previousHub);
    }

    public function testScheduledCommandChecksInAtStartAndEnd(): void
    {
        $transport = $this->installClient(new RecordingTransport());

        $this->runCommand(new ConsoleSubscriber(true), 'app:update-payments', 0);

        $checkIns = $this->checkInsOf($transport);
        self::assertCount(2, $checkIns);
        self::assertSame('app-update-payments', $checkIns[0]->getMonitorSlug());
        self::assertSame('in_progress', (string)$checkIns[0]->getStatus());
        self::assertSame('ok', (string)$checkIns[1]->getStatus());
        self::assertSame($checkIns[0]->getId(), $checkIns[1]->getId());
        self::assertSame(
            [
                'schedule' => ['type' => 'crontab', 'value' => '*/5 * * * *', 'unit' => ''],
                'checkin_margin' => 2,
                'max_runtime' => 5,
                'failure_issue_threshold' => 3,
                'recovery_threshold' => 1,
            ],
            array_filter(
                $checkIns[0]->getMonitorConfig()?->toArray() ?? [],
                static fn (mixed $value): bool => $value !== null,
            ),
        );
    }

    public function testNonZeroExitChecksInAsError(): void
    {
        $transport = $this->installClient(new RecordingTransport());

        $this->runCommand(new ConsoleSubscriber(true), 'app:update-payments', 1);

        $checkIns = $this->checkInsOf($transport);
        self::assertCount(2, $checkIns);
        self::assertSame('error', (string)$checkIns[1]->getStatus());
    }

    public function testUnscheduledCommandSendsNoCheckIn(): void
    {
        $transport = $this->installClient(new RecordingTransport());

        $this->runCommand(new ConsoleSubscriber(true), 'list', 0);

        self::assertCount(0, $this->checkInsOf($transport));
    }

    public function testDisabledSubscriberSendsNoCheckIn(): void
    {
        $transport = $this->installClient(new RecordingTransport());

        $this->runCommand(new ConsoleSubscriber(false), 'app:update-payments', 0);

        self::assertCount(0, $this->checkInsOf($transport));
    }

    public function testCommandStillSendsItsTransaction(): void
    {
        $transport = $this->installClient(new RecordingTransport());

        $this->runCommand(new ConsoleSubscriber(true), 'app:update-payments', 0);

        $transactions = array_values(array_filter(
            $transport->sentEvents,
            static fn (Event $event): bool => $event->getTransaction() === 'app:update-payments',
        ));
        self::assertCount(1, $transactions);
    }

    public function testFailingTransportDoesNotBreakTheCommand(): void
    {
        $transport = $this->installClient(new RecordingTransport(true));

        $this->runCommand(new ConsoleSubscriber(true), 'app:update-payments', 0);

        self::assertCount(3, $transport->sentEvents);
    }

    private function installClient(RecordingTransport $transport): RecordingTransport
    {
        $client = ClientBuilder::create([
            'dsn' => 'https://public@example.com/1',
            'traces_sample_rate' => 1.0,
            'default_integrations' => false,
        ])->setTransport($transport)->getClient();
        SentrySdk::setCurrentHub(new Hub($client));

        return $transport;
    }

    private function runCommand(ConsoleSubscriber $subscriber, string $name, int $exitCode): void
    {
        $command = new Command($name);
        $input = new ArrayInput([]);
        $output = new NullOutput();

        $subscriber->onCommand(new ConsoleCommandEvent($command, $input, $output));
        $subscriber->onTerminate(new ConsoleTerminateEvent($command, $input, $output, $exitCode));
    }

    /**
     * @return list<CheckIn>
     */
    private function checkInsOf(RecordingTransport $transport): array
    {
        return array_values(array_filter(array_map(
            static fn (Event $event): ?CheckIn => $event->getCheckIn(),
            $transport->sentEvents,
        )));
    }
}
