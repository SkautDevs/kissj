<?php

declare(strict_types=1);

namespace Tests\Unit\Telemetry\Sentry;

use kissj\Telemetry\Sentry\UrlRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sentry\Breadcrumb;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\Logs\Log;
use Sentry\Logs\LogLevel;
use Sentry\State\Hub;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\TransactionContext;

class UrlRedactorTest extends TestCase
{
    private const string FIO_TOKEN = 'Ab3dEf9hAb3dEf9hAb3dEf9hAb3dEf9hAb3dEf9hAb3dEf9hAb3dEf9hAb3dEf9h';
    private const string FIO_URL = 'https://fioapi.fio.cz/v1/rest/last/' . self::FIO_TOKEN . '/transactions.json';

    public function testRedactsLoginTokenFromTryLoginPath(): void
    {
        self::assertSame(
            'http://kissj.net/v2/event/cej26/tryLogin/' . UrlRedactor::REDACTED,
            UrlRedactor::redact('http://kissj.net/v2/event/cej26/tryLogin/82a97187f09d55218e59bd91188262e4'),
        );
    }

    public function testRedactsOtTokenWhenItIsTheOnlyQueryParameter(): void
    {
        self::assertSame(
            'http://kissj.net/v2/event/korbo26/login?ot_token=' . UrlRedactor::REDACTED,
            UrlRedactor::redact('http://kissj.net/v2/event/korbo26/login?ot_token=fishy-yale-expensive-jake'),
        );
    }

    public function testRedactsOtTokenInBareQueryStringWithoutLeadingQuestionMark(): void
    {
        self::assertSame(
            'ot_token=' . UrlRedactor::REDACTED,
            UrlRedactor::redact('ot_token=fishy-yale-expensive-jake'),
        );
    }

    public function testRedactsOtTokenWhenItIsNotTheFirstParameter(): void
    {
        self::assertSame(
            'lang=cs&ot_token=' . UrlRedactor::REDACTED . '&page=2',
            UrlRedactor::redact('lang=cs&ot_token=fishy-yale-expensive-jake&page=2'),
        );
    }

    public function testRedactsTtlTokenInQueryString(): void
    {
        self::assertSame(
            'http://kissj.net/v2/event/navigamus27/login?ttl_token=' . UrlRedactor::REDACTED . '&lang=cs',
            UrlRedactor::redact('http://kissj.net/v2/event/navigamus27/login?ttl_token=secret-team-token&lang=cs'),
        );
    }

    public function testRedactsBothRegistrationTokensInOneQueryString(): void
    {
        self::assertSame(
            'ot_token=' . UrlRedactor::REDACTED . '&ttl_token=' . UrlRedactor::REDACTED,
            UrlRedactor::redact('ot_token=a&ttl_token=b'),
        );
    }

    public function testScrubsTtlTokenFromPostedRequestData(): void
    {
        $event = Event::createEvent();
        $event->setRequest([
            'data' => ['ttl_token' => 'secret-team-token', 'email' => 'scout@example.com'],
        ]);

        self::assertSame(
            ['ttl_token' => UrlRedactor::REDACTED, 'email' => 'scout@example.com'],
            UrlRedactor::scrub($event)->getRequest()['data'],
        );
    }

    public function testPreservesQueryStringFollowingARedactedTryLoginSegment(): void
    {
        self::assertSame(
            '/v2/event/cej26/tryLogin/' . UrlRedactor::REDACTED . '?lang=cs',
            UrlRedactor::redact('/v2/event/cej26/tryLogin/82a97187f09d55218e59bd91188262e4?lang=cs'),
        );
    }

    public function testRedactsBothTokenKindsInOneUrl(): void
    {
        self::assertSame(
            '/v2/event/cej26/tryLogin/' . UrlRedactor::REDACTED . '?ot_token=' . UrlRedactor::REDACTED,
            UrlRedactor::redact('/v2/event/cej26/tryLogin/abc123?ot_token=def456'),
        );
    }

    public function testLeavesUrlWithoutTokensUntouched(): void
    {
        self::assertSame(
            'http://kissj.net/v2/event/cej26/getDashboard',
            UrlRedactor::redact('http://kissj.net/v2/event/cej26/getDashboard'),
        );
    }

    public function testDoesNotMatchAQueryParameterMerelyEndingInOtToken(): void
    {
        self::assertSame(
            'not_ot_token=keepme',
            UrlRedactor::redact('not_ot_token=keepme'),
        );
    }

    public function testIsIdempotent(): void
    {
        $once = UrlRedactor::redact('/v2/event/cej26/tryLogin/abc123?ot_token=def456');

        self::assertSame($once, UrlRedactor::redact($once));
    }

    public function testScrubsRequestUrlAndQueryString(): void
    {
        $event = Event::createEvent();
        $event->setRequest([
            'url' => 'http://kissj.net/v2/event/korbo26/login?ot_token=fishy-yale-expensive-jake',
            'query_string' => 'ot_token=fishy-yale-expensive-jake',
            'method' => 'GET',
        ]);

        $request = UrlRedactor::scrub($event)->getRequest();

        self::assertSame(
            'http://kissj.net/v2/event/korbo26/login?ot_token=' . UrlRedactor::REDACTED,
            $request['url'],
        );
        self::assertSame('ot_token=' . UrlRedactor::REDACTED, $request['query_string']);
        self::assertSame('GET', $request['method'], 'unrelated request keys must survive');
    }

    public function testScrubsOtTokenFromPostedRequestData(): void
    {
        $event = Event::createEvent();
        $event->setRequest([
            'data' => ['ot_token' => 'fishy-yale-expensive-jake', 'email' => 'scout@example.com'],
        ]);

        $request = UrlRedactor::scrub($event)->getRequest();

        self::assertSame(
            ['ot_token' => UrlRedactor::REDACTED, 'email' => 'scout@example.com'],
            $request['data'],
        );
    }

    public function testLeavesRequestDataWithoutOtTokenUntouched(): void
    {
        $event = Event::createEvent();
        $event->setRequest(['data' => ['email' => 'scout@example.com']]);

        self::assertSame(['email' => 'scout@example.com'], UrlRedactor::scrub($event)->getRequest()['data']);
    }

    public function testScrubsTokenBearingHeaderValuesInBothStringAndArrayShapes(): void
    {
        $event = Event::createEvent();
        $event->setRequest([
            'headers' => [
                'Referer' => 'http://kissj.net/v2/event/korbo26/login?ot_token=fishy-yale-expensive-jake',
                'X-Forwarded-Uri' => ['/v2/event/cej26/tryLogin/82a97187f09d55218e59bd91188262e4'],
                'Accept' => 'text/html',
            ],
        ]);

        $headers = UrlRedactor::scrub($event)->getRequest()['headers'];

        self::assertSame(
            [
                'Referer' => 'http://kissj.net/v2/event/korbo26/login?ot_token=' . UrlRedactor::REDACTED,
                'X-Forwarded-Uri' => ['/v2/event/cej26/tryLogin/' . UrlRedactor::REDACTED],
                'Accept' => 'text/html',
            ],
            $headers,
        );
    }

    public function testScrubsTokenFromTransactionName(): void
    {
        $event = Event::createTransaction();
        $event->setTransaction('GET /v2/event/cej26/tryLogin/82a97187f09d55218e59bd91188262e4');

        self::assertSame(
            'GET /v2/event/cej26/tryLogin/' . UrlRedactor::REDACTED,
            UrlRedactor::scrub($event)->getTransaction(),
        );
    }

    public function testScrubsHttpContextUrl(): void
    {
        $event = Event::createEvent();
        $event->setContext('http', [
            'url' => 'http://kissj.net/v2/event/cej26/tryLogin/82a97187f09d55218e59bd91188262e4',
            'http_method' => 'GET',
        ]);

        $contexts = UrlRedactor::scrub($event)->getContexts();

        self::assertSame(
            'http://kissj.net/v2/event/cej26/tryLogin/' . UrlRedactor::REDACTED,
            $contexts['http']['url'],
        );
        self::assertSame('GET', $contexts['http']['http_method'], 'unrelated context keys must survive');
    }

    public function testScrubsMessageAndPreservesParamsAndFormatted(): void
    {
        $event = Event::createEvent();
        $event->setMessage(
            'Denied with reason: %reason%',
            ['%reason%' => 'see http://kissj.net/v2/event/korbo26/login?ot_token=fishy-yale-expensive-jake'],
            'Denied with reason: see http://kissj.net/v2/event/korbo26/login?ot_token=fishy-yale-expensive-jake',
        );

        $scrubbed = UrlRedactor::scrub($event);

        self::assertSame('Denied with reason: %reason%', $scrubbed->getMessage());
        self::assertSame(
            ['%reason%' => 'see http://kissj.net/v2/event/korbo26/login?ot_token=' . UrlRedactor::REDACTED],
            $scrubbed->getMessageParams(),
        );
        self::assertSame(
            'Denied with reason: see http://kissj.net/v2/event/korbo26/login?ot_token=' . UrlRedactor::REDACTED,
            $scrubbed->getMessageFormatted(),
        );
    }

    public function testScrubbingAnEventWithoutMessageOrRequestIsSafe(): void
    {
        $event = Event::createEvent();

        $scrubbed = UrlRedactor::scrub($event);

        self::assertNull($scrubbed->getMessage());
        self::assertSame([], $scrubbed->getRequest());
    }

    public function testScrubLogRedactsBodyAndStringAttributes(): void
    {
        $log = new Log(1.0, 'trace', LogLevel::info(), 'Visited /login?ot_token=xyz');
        $log->setAttribute('url', '/v2/kissj/tryLogin/abc123');
        $log->setAttribute('count', 3);

        $scrubbed = UrlRedactor::scrubLog($log);

        self::assertSame('Visited /login?ot_token=' . UrlRedactor::REDACTED, $scrubbed->getBody());
        self::assertSame(
            '/v2/kissj/tryLogin/' . UrlRedactor::REDACTED,
            $scrubbed->attributes()->get('url')?->getValue(),
        );
        self::assertSame(3, $scrubbed->attributes()->get('count')?->getValue());
    }

    public function testRedactsProgrammeImageName(): void
    {
        self::assertSame(
            'https://kissj.net/v3/programme/image/' . UrlRedactor::REDACTED,
            UrlRedactor::redact('https://kissj.net/v3/programme/image/0123456789abcdef0123456789abcdef'),
        );
    }

    public function testRedactsProgrammeImageNameAndKeepsThumbSuffix(): void
    {
        self::assertSame(
            'GET /v3/programme/image/' . UrlRedactor::REDACTED . '/thumb',
            UrlRedactor::redact('GET /v3/programme/image/0123456789abcdef0123456789abcdef/thumb'),
        );
    }

    public function testRedactingAProgrammeImageNameIsIdempotent(): void
    {
        $once = UrlRedactor::redact('/v3/programme/image/0123456789abcdef0123456789abcdef/thumb');

        self::assertSame($once, UrlRedactor::redact($once));
    }

    public function testRedactsLoginTokenInJsonEscapedUrl(): void
    {
        $encoded = json_encode(['/v2/e/tryLogin/abc123']);
        self::assertIsString($encoded);

        self::assertSame(
            '["\\/v2\\/e\\/tryLogin\\/' . UrlRedactor::REDACTED . '"]',
            UrlRedactor::redact($encoded),
        );
    }

    public function testRedactsJsonEscapedProgrammeImageName(): void
    {
        $encoded = json_encode(['/v3/programme/image/0123456789abcdef0123456789abcdef']);
        self::assertIsString($encoded);

        self::assertSame(
            '["\\/v3\\/programme\\/image\\/' . UrlRedactor::REDACTED . '"]',
            UrlRedactor::redact($encoded),
        );
    }

    public function testRedactsJsonEscapedProgrammeImageNameAndKeepsThumbSuffix(): void
    {
        $encoded = json_encode(['/v3/programme/image/0123456789abcdef0123456789abcdef/thumb']);
        self::assertIsString($encoded);

        self::assertSame(
            '["\\/v3\\/programme\\/image\\/' . UrlRedactor::REDACTED . '\\/thumb"]',
            UrlRedactor::redact($encoded),
        );
    }

    public function testRedactsOnlyTheProgrammeImageNameInFreeText(): void
    {
        self::assertSame(
            'GET /v3/programme/image/' . UrlRedactor::REDACTED . ' HTTP/1.1',
            UrlRedactor::redact('GET /v3/programme/image/0123456789abcdef0123456789abcdef HTTP/1.1'),
        );
    }

    public function testRedactsDealToken(): void
    {
        self::assertSame(
            'https://kissj.net/v3/deal/' . UrlRedactor::REDACTED,
            UrlRedactor::redact('https://kissj.net/v3/deal/' . str_repeat('0123456789abcdef', 4)),
        );
    }

    public function testRedactsDealTokenAndKeepsCompletionSuffix(): void
    {
        self::assertSame(
            'POST /v3/deal/' . UrlRedactor::REDACTED . '/completion',
            UrlRedactor::redact('POST /v3/deal/' . str_repeat('0123456789abcdef', 4) . '/completion'),
        );
    }

    public function testRedactsJsonEscapedDealToken(): void
    {
        $encoded = json_encode(['/v3/deal/' . str_repeat('0123456789abcdef', 4)]);
        self::assertIsString($encoded);

        self::assertSame('["\\/v3\\/deal\\/' . UrlRedactor::REDACTED . '"]', UrlRedactor::redact($encoded));
    }

    public function testRedactsJsonEscapedDealTokenAndKeepsCompletionSuffix(): void
    {
        $encoded = json_encode(['/v3/deal/' . str_repeat('0123456789abcdef', 4) . '/completion']);
        self::assertIsString($encoded);

        self::assertSame(
            '["\\/v3\\/deal\\/' . UrlRedactor::REDACTED . '\\/completion"]',
            UrlRedactor::redact($encoded),
        );
    }

    /** @return array<string, array{string}> */
    public static function fioUrlProvider(): array
    {
        $t = self::FIO_TOKEN;

        return [
            'periods' => ["https://fioapi.fio.cz/v1/rest/periods/$t/2026-01-01/2026-01-31/transactions.json"],
            'last' => ["https://fioapi.fio.cz/v1/rest/last/$t/transactions.json"],
            'by id' => ["https://fioapi.fio.cz/v1/rest/by-id/$t/2026/7/transactions.json"],
            'set last id' => ["https://fioapi.fio.cz/v1/rest/set-last-id/$t/123/"],
            'unknown shape' => ["https://fioapi.fio.cz/anything/new/$t"],
            'uppercase host' => ["https://FIOAPI.FIO.CZ/v1/rest/last/$t/transactions.json"],
            'json escaped' => ['https:\/\/fioapi.fio.cz\/v1\/rest\/last\/' . $t . '\/transactions.json'],
            'guzzle message' => [
                "Client error: `GET https://fioapi.fio.cz/v1/rest/last/$t/transactions.json` resulted in",
            ],
        ];
    }

    #[DataProvider('fioUrlProvider')]
    public function testFioUrlsLoseEverythingAfterTheHost(string $value): void
    {
        $redacted = UrlRedactor::redact($value);

        self::assertStringNotContainsString('Ab3dEf9hA', $redacted);
        self::assertStringContainsString('fioapi.fio.cz', $redacted);
        self::assertStringContainsString('<url-redacted>', $redacted);
    }

    public function testGuzzleMessageKeepsItsTail(): void
    {
        self::assertStringEndsWith(
            '` resulted in',
            UrlRedactor::redact('Client error: `GET ' . self::FIO_URL . '` resulted in'),
        );
    }

    public function testScrubsFioUrlFromSpanDescriptionAndData(): void
    {
        $span = (new Hub())->startTransaction(new TransactionContext())
            ->startChild((new SpanContext())->setDescription('GET ' . self::FIO_URL));
        $span->setData(['url.full' => self::FIO_URL, 'http.response.status_code' => 200]);
        $event = Event::createTransaction();
        $event->setSpans([$span]);

        $scrubbed = UrlRedactor::scrub($event)->getSpans()[0];

        self::assertStringNotContainsString('Ab3dEf9hA', (string) $scrubbed->getDescription());
        self::assertIsString($scrubbed->getData('url.full'));
        self::assertStringNotContainsString('Ab3dEf9hA', $scrubbed->getData('url.full'));
        self::assertSame(200, $scrubbed->getData('http.response.status_code'));
    }

    public function testScrubsFioUrlFromBreadcrumbMessageAndMetadata(): void
    {
        $event = Event::createEvent();
        $event->setBreadcrumb([
            new Breadcrumb(Breadcrumb::LEVEL_INFO, Breadcrumb::TYPE_HTTP, 'http', 'GET ' . self::FIO_URL, [
                'url' => self::FIO_URL,
                'http.response.status_code' => 200,
            ]),
        ]);

        $breadcrumb = UrlRedactor::scrub($event)->getBreadcrumbs()[0];

        self::assertStringNotContainsString('Ab3dEf9hA', (string) $breadcrumb->getMessage());
        self::assertIsString($breadcrumb->getMetadata()['url']);
        self::assertStringNotContainsString('Ab3dEf9hA', $breadcrumb->getMetadata()['url']);
        self::assertSame(200, $breadcrumb->getMetadata()['http.response.status_code']);
    }

    public function testScrubsFioUrlFromExceptionValue(): void
    {
        $event = Event::createEvent();
        $event->setExceptions(
            [new ExceptionDataBag(new RuntimeException('Client error: `GET ' . self::FIO_URL . '`'))],
        );

        $exception = UrlRedactor::scrub($event)->getExceptions()[0];

        self::assertStringNotContainsString('Ab3dEf9hA', $exception->getValue());
    }

    public function testRedactsA32HexKeyFromAnS3Url(): void
    {
        $redacted = UrlRedactor::redact('https://s3.example.com/kissj-bucket/0123456789abcdef0123456789abcdef');

        self::assertStringNotContainsString('0123456789abcdef0123456789abcdef', $redacted);
        self::assertSame('https://s3.example.com/kissj-bucket/' . UrlRedactor::REDACTED, $redacted);
    }

    public function testRedactsAJsonEscaped32HexKeyAndKeepsTheFollowingSegment(): void
    {
        self::assertSame(
            'https:\\/\\/s3.example.com\\/kissj-bucket\\/' . UrlRedactor::REDACTED . '\\/thumb',
            UrlRedactor::redact('https:\\/\\/s3.example.com\\/kissj-bucket\\/0123456789abcdef0123456789abcdef\\/thumb'),
        );
    }

    /** @return array<string, array{string}> */
    public static function nonKeySegmentProvider(): array
    {
        return [
            '31 hex' => ['https://s3.example.com/kissj-bucket/0123456789abcdef0123456789abcde'],
            '33 hex' => ['https://s3.example.com/kissj-bucket/0123456789abcdef0123456789abcdef0'],
            '64 hex' => ['https://s3.example.com/kissj-bucket/' . str_repeat('0123456789abcdef', 4)],
            'uppercase hex' => ['https://s3.example.com/kissj-bucket/0123456789ABCDEF0123456789ABCDEF'],
        ];
    }

    #[DataProvider('nonKeySegmentProvider')]
    public function testLeavesSegmentsThatAreNot32LowercaseHexUntouched(string $url): void
    {
        self::assertSame($url, UrlRedactor::redact($url));
    }
}
