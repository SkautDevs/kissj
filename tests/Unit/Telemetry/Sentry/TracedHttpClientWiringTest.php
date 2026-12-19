<?php

declare(strict_types=1);

namespace Tests\Unit\Telemetry\Sentry;

use DI\Container;
use DI\ContainerBuilder;
use GuzzleHttp\Client;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Sentry\ClientBuilder;
use Sentry\Event;
use Sentry\SentrySdk;
use Sentry\State\Hub;
use Sentry\State\HubInterface;
use Sentry\Tracing\TransactionContext;

class TracedHttpClientWiringTest extends TestCase
{
    use ProductionContainerDefinition;

    private HubInterface $previousHub;
    private Container $container;

    protected function setUp(): void
    {
        $this->previousHub = SentrySdk::getCurrentHub();
        $this->container = (new ContainerBuilder())->addDefinitions($this->getProductionContainerDefinition())->build();
    }

    protected function tearDown(): void
    {
        SentrySdk::setCurrentHub($this->previousHub);
    }

    public function testGuzzleClientRecordsASpanForEachRequest(): void
    {
        $client = $this->container->get(Client::class);
        self::assertInstanceOf(Client::class, $client);
        $transport = new RecordingTransport();
        $hub = new Hub(ClientBuilder::create(['traces_sample_rate' => 1.0])->setTransport($transport)->getClient());
        SentrySdk::setCurrentHub($hub);
        $transaction = $hub->startTransaction(new TransactionContext('wiring'));
        $hub->setSpan($transaction);

        $client->requestAsync('GET', 'http://127.0.0.1:1/', ['connect_timeout' => 1])->wait(false);
        $transaction->finish();

        self::assertInstanceOf(Event::class, $transport->sentEvent);
        $spans = $transport->sentEvent->getSpans();
        self::assertCount(1, $spans);
        self::assertSame('http.client', $spans[0]->getOp());
        self::assertSame('auto.http.guzzle', $spans[0]->getOrigin());
    }

    public function testPsrClientIsTheTracedGuzzleClient(): void
    {
        self::assertSame($this->container->get(Client::class), $this->container->get(ClientInterface::class));
    }
}
