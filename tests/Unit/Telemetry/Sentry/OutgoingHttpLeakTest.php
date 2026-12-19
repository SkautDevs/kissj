<?php

declare(strict_types=1);

namespace Tests\Unit\Telemetry\Sentry;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sentry\ClientBuilder;
use Sentry\Options;
use Sentry\SentrySdk;
use Sentry\State\Hub;
use Sentry\State\HubInterface;
use Sentry\Tracing\GuzzleTracingMiddleware;
use Sentry\Tracing\TransactionContext;

class OutgoingHttpLeakTest extends TestCase
{
    use ProductionContainerDefinition;

    private const string FIO_TOKEN = 'Ab3dEf9hAb3dEf9hAb3dEf9hAb3dEf9hAb3dEf9hAb3dEf9hAb3dEf9hAb3dEf9h';
    private const string S3_KEY = '0123456789abcdef0123456789abcdef';

    private HubInterface $previousHub;
    private MockHandler $mock;
    private string $transactionPayload;
    private string $errorPayload;

    protected function setUp(): void
    {
        $this->previousHub = SentrySdk::getCurrentHub();

        $production = $this->getProductionSentryOptions();
        $options = new Options([
            'dsn' => 'https://public@sentry.example.com/1',
            'traces_sample_rate' => 1.0,
            'http_compression' => false,
            'default_integrations' => false,
            'send_default_pii' => $production->shouldSendDefaultPii(),
            'before_send' => $production->getBeforeSendCallback(),
            'before_send_transaction' => $production->getBeforeSendTransactionCallback(),
            'trace_propagation_targets' => $production->getTracePropagationTargets(),
        ]);
        $httpClient = new RecordingHttpClient();
        $hub = new Hub((new ClientBuilder($options))->setHttpClient($httpClient)->getClient());
        SentrySdk::setCurrentHub($hub);

        $transaction = $hub->startTransaction(new TransactionContext('fio download'));
        $hub->setSpan($transaction);

        $this->mock = new MockHandler([new Response(200, [], '{}'), new Response(200, [], '{}')]);
        $stack = HandlerStack::create($this->mock);
        $stack->push(GuzzleTracingMiddleware::trace());
        $client = new Client(['handler' => $stack]);
        $client->get('https://fioapi.fio.cz/v1/rest/last/' . self::FIO_TOKEN . '/transactions.json');
        $client->get('https://s3.example.com/kissj-bucket/' . self::S3_KEY);

        $transaction->finish();
        $hub->captureException(new RuntimeException('boom'));

        self::assertCount(2, $httpClient->sentBodies);
        [$this->transactionPayload, $this->errorPayload] = $httpClient->sentBodies;
    }

    protected function tearDown(): void
    {
        SentrySdk::setCurrentHub($this->previousHub);
    }

    public function testFioTokenIsAbsentFromTheWholePayload(): void
    {
        self::assertStringNotContainsString('Ab3dEf9hA', $this->transactionPayload);
        self::assertStringNotContainsString('Ab3dEf9hA', $this->errorPayload);
        self::assertStringContainsString('fioapi.fio.cz', $this->transactionPayload);
        self::assertStringContainsString('fioapi.fio.cz', $this->errorPayload);
    }

    public function testS3KeyIsAbsentFromTheWholePayload(): void
    {
        self::assertStringNotContainsString(self::S3_KEY, $this->transactionPayload);
        self::assertStringNotContainsString(self::S3_KEY, $this->errorPayload);
        self::assertStringContainsString('s3.example.com', $this->transactionPayload);
        self::assertStringContainsString('s3.example.com', $this->errorPayload);
    }

    public function testNoTraceHeadersReachTheThirdParty(): void
    {
        $request = $this->mock->getLastRequest();
        self::assertNotNull($request);
        self::assertFalse($request->hasHeader('sentry-trace'));
        self::assertFalse($request->hasHeader('baggage'));
    }
}
