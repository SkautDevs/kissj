<?php

declare(strict_types=1);

namespace Tests\Unit\Telemetry\Sentry;

use Exception;
use kissj\Telemetry\Sentry\SkautisSpanListener;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\State\Hub;
use Sentry\State\HubInterface;
use Sentry\Tracing\Span;
use Sentry\Tracing\TransactionContext;
use Skautis\SkautisQuery;

class SkautisSpanListenerTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private HubInterface $previousHub;
    private RecordingTransport $transport;
    private Hub $hub;

    protected function setUp(): void
    {
        $this->previousHub = SentrySdk::getCurrentHub();

        $this->transport = new RecordingTransport();
        $this->hub = new Hub(
            ClientBuilder::create(['traces_sample_rate' => 1.0])->setTransport($this->transport)->getClient(),
        );
        SentrySdk::setCurrentHub($this->hub);
    }

    protected function tearDown(): void
    {
        SentrySdk::setCurrentHub($this->previousHub);
    }

    public function testSuccessfulCallBecomesASpan(): void
    {
        $query = new SkautisQuery('UserDetail', ['ID_Login' => 'secret-login-token']);
        $query->done(['ID' => 1]);

        $span = $this->recordSpan($query);

        self::assertSame('http.client', $span->getOp());
        self::assertSame('skautIS UserDetail', $span->getDescription());
        self::assertNull($span->getStatus());
        self::assertSame([], $span->getData());
        self::assertSame([], $span->getTags());
    }

    public function testSpanStartsTheQueryDurationBeforeItEnds(): void
    {
        $query = new SkautisQuery('UserDetail', ['ID_Login' => 'secret-login-token']);
        $query->done(['ID' => 1]);
        $query->time = 3;

        $span = $this->recordSpan($query);

        self::assertEqualsWithDelta((float) $span->getEndTimestamp() - 3, $span->getStartTimestamp(), 0.000001);
    }

    public function testFailedCallMarksTheSpan(): void
    {
        $query = new SkautisQuery('UserDetail', ['ID_Login' => 'secret-login-token']);
        $query->done(null, new Exception('x'));

        $span = $this->recordSpan($query);

        self::assertSame('internal_error', (string) $span->getStatus());
    }

    public function testWithoutATransactionItDoesNothing(): void
    {
        $query = new SkautisQuery('UserDetail', ['ID_Login' => 'secret-login-token']);
        $query->done(['ID' => 1]);

        (new SkautisSpanListener())($query);

        self::assertNull($this->hub->getSpan());
        self::assertSame([], $this->transport->sentEvents);
    }

    public function testUnsampledParentGetsNoChildSpan(): void
    {
        $query = new SkautisQuery('UserDetail', ['ID_Login' => 'secret-login-token']);
        $query->done(['ID' => 1]);
        $parent = Mockery::mock(Span::class);
        $parent->shouldReceive('getSampled')->andReturn(false);
        $parent->shouldNotReceive('startChild');
        $this->hub->setSpan($parent);

        (new SkautisSpanListener())($query);
    }

    private function recordSpan(SkautisQuery $query): Span
    {
        $transaction = $this->hub->startTransaction(new TransactionContext('skautis login'));
        $this->hub->setSpan($transaction);

        (new SkautisSpanListener())($query);

        $transaction->finish();

        self::assertInstanceOf(Event::class, $this->transport->sentEvent);
        $spans = $this->transport->sentEvent->getSpans();
        self::assertCount(1, $spans);

        return $spans[0];
    }
}
