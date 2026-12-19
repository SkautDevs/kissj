<?php

declare(strict_types=1);

namespace kissj\Telemetry\Sentry;

use Sentry\CheckInStatus;
use Sentry\MonitorConfig;
use Sentry\MonitorSchedule;
use Sentry\SentrySdk;
use Sentry\Tracing\Span;
use Sentry\Tracing\SpanStatus;
use Sentry\Tracing\Transaction;
use Sentry\Tracing\TransactionContext;
use Sentry\Tracing\TransactionSource;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

use function Sentry\captureCheckIn;
use function Sentry\captureException;

class ConsoleSubscriber implements EventSubscriberInterface
{
    private const array MONITOR_SCHEDULES = ['app:update-payments' => '*/5 * * * *'];

    /**
     * @var list<array{
     *     transaction: Transaction,
     *     previousSpan: ?Span,
     *     checkInId: ?string,
     *     startedAt: float,
     *     name: string,
     * }>
     */
    private array $stack = [];

    public function __construct(private readonly bool $sendsCheckIns)
    {
    }

    /**
     * @return array<string, string>
     */
    public static function getSubscribedEvents(): array
    {
        return [
            ConsoleEvents::COMMAND => 'onCommand',
            ConsoleEvents::ERROR => 'onError',
            ConsoleEvents::TERMINATE => 'onTerminate',
        ];
    }

    public function onCommand(ConsoleCommandEvent $event): void
    {
        $name = $event->getCommand()?->getName() ?? 'unknown';

        $context = TransactionContext::make()
            ->setName($name)
            ->setSource(TransactionSource::task())
            ->setOp('console.command');

        $hub = SentrySdk::getCurrentHub();
        $previousSpan = $hub->getSpan();
        $transaction = $hub->startTransaction($context);
        $hub->setSpan($transaction);
        $this->stack[] = [
            'transaction' => $transaction,
            'previousSpan' => $previousSpan,
            'checkInId' => $this->startCheckIn($name),
            'startedAt' => microtime(true),
            'name' => $name,
        ];
    }

    public function onError(ConsoleErrorEvent $event): void
    {
        captureException($event->getError());

        $lastKey = array_key_last($this->stack);
        if ($lastKey === null) {
            return;
        }

        $this->stack[$lastKey]['transaction']->setStatus(SpanStatus::internalError());
    }

    public function onTerminate(ConsoleTerminateEvent $event): void
    {
        $frame = array_pop($this->stack);
        if ($frame === null) {
            return;
        }

        $frame['transaction']->setData(['exit_code' => $event->getExitCode()]);
        $frame['transaction']->finish();
        SentrySdk::getCurrentHub()->setSpan($frame['previousSpan']);

        if ($frame['checkInId'] !== null) {
            captureCheckIn(
                $this->monitorSlug($frame['name']),
                $event->getExitCode() === 0 ? CheckInStatus::ok() : CheckInStatus::error(),
                microtime(true) - $frame['startedAt'],
                $this->monitorConfig($frame['name']),
                $frame['checkInId'],
            );
        }
    }

    private function startCheckIn(string $name): ?string
    {
        if ($this->sendsCheckIns === false || array_key_exists($name, self::MONITOR_SCHEDULES) === false) {
            return null;
        }

        return captureCheckIn(
            $this->monitorSlug($name),
            CheckInStatus::inProgress(),
            null,
            $this->monitorConfig($name),
        );
    }

    private function monitorSlug(string $name): string
    {
        return str_replace(':', '-', $name);
    }

    private function monitorConfig(string $name): MonitorConfig
    {
        return new MonitorConfig(
            MonitorSchedule::crontab(self::MONITOR_SCHEDULES[$name]),
            checkinMargin: 2,
            maxRuntime: 5,
            failureIssueThreshold: 3,
            recoveryThreshold: 1,
        );
    }
}
