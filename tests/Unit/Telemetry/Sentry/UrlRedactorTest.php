<?php

declare(strict_types=1);

namespace Tests\Unit\Telemetry\Sentry;

use kissj\Telemetry\Sentry\UrlRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sentry\Event;
use Sentry\ExceptionDataBag;
use Sentry\Logs\Log;
use Sentry\Logs\LogLevel;

class UrlRedactorTest extends TestCase
{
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
            ['ttl_token' => '<redacted>', 'email' => '<redacted>'],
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
            ['ot_token' => '<redacted>', 'email' => '<redacted>'],
            $request['data'],
        );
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

    public function testKeepsPostedValuesOnTheSafeList(): void
    {
        $data = [
            'tshirtSize' => 'XL',
            'arrivalDate' => '2027-05-28',
            'preferredPosition' => ['kitchen', 'medic'],
            'roles' => ['ist'],
            'newPrice' => '1800',
            'maximalClosedPatrolsCount' => '40',
        ];

        self::assertSame($data, $this->scrubBody($data));
    }

    public function testMasksPostedValuesOutsideTheSafeList(): void
    {
        $data = [
            'healthProblems' => 'asthma',
            'psychicalHealthProblems' => '',
            'foodPreferences' => 'detail.foodGlutenFree',
            'birthDate' => '2012-03-04',
            'tshirtSize' => 'XL',
            'skautIS_Token' => 'secret-token',
            'selectedMembers' => ['12', '15'],
            'parentalConsent' => ['client_filename' => 'souhlas_Jan_Novak.pdf', 'size' => 1200],
            'TshirtSize' => 'XL',
            'fieldNobodyListed' => 'value',
            0 => 'numeric key',
        ];

        self::assertSame(
            [
                'healthProblems' => '<redacted>',
                'psychicalHealthProblems' => '<redacted>',
                'foodPreferences' => '<redacted>',
                'birthDate' => '<redacted>',
                'tshirtSize' => 'XL',
                'skautIS_Token' => '<redacted>',
                'selectedMembers' => '<redacted>',
                'parentalConsent' => '<redacted>',
                'TshirtSize' => '<redacted>',
                'fieldNobodyListed' => '<redacted>',
                0 => '<redacted>',
            ],
            $this->scrubBody($data),
        );
    }

    public function testMasksARawTextBodyAsAWhole(): void
    {
        self::assertSame('<redacted>', $this->scrubBody('{"healthProblems":"asthma"'));
    }

    #[DataProvider('provideDatabaseErrors')]
    public function testCutsQuotedRowsAndSqlFromDatabaseErrors(string $message, string $expected): void
    {
        self::assertSame($expected, UrlRedactor::redact($message));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideDatabaseErrors(): iterable
    {
        $notNull = 'null value in column "id" of relation "participant" violates not-null constraint';
        $badDate = 'invalid input syntax for type date: "31.2.2027"';

        yield 'failing row' => [$notNull . "\nDETAIL:  Failing row contains (null, asthma).", $notNull];
        yield 'line break in a value' => [
            $notNull . "\nDETAIL:  Failing row contains (null, asthma\npollen).",
            $notNull,
        ];
        yield 'quoted sql' => [
            $badDate . "\nLINE 1: UPDATE participant SET health='asthma'\n               ^",
            $badDate,
        ];
        yield 'json encoded' => [$notNull . '\nDETAIL:  Failing row contains (null, asthma)."}', $notNull];
    }

    public function testKeepsOrdinaryMessagesWithSeveralLines(): void
    {
        $message = "Saving failed\n#0 /var/www/html/src/A.php(12): kissj\\A->save()\nmore detail: none on line 5";

        self::assertSame($message, UrlRedactor::redact($message));
    }

    public function testScrubsEveryExceptionOfAChain(): void
    {
        $event = Event::createEvent();
        $event->setExceptions([
            new ExceptionDataBag(new RuntimeException("not saved\nDETAIL:  Failing row contains (asthma).")),
            new ExceptionDataBag(new RuntimeException('see /v2/event/cej26/tryLogin/abc123')),
        ]);

        self::assertSame(
            ['not saved', 'see /v2/event/cej26/tryLogin/' . UrlRedactor::REDACTED],
            array_map(
                static fn (ExceptionDataBag $exception): string => $exception->getValue(),
                UrlRedactor::scrub($event)->getExceptions(),
            ),
        );
    }

    public function testCutsQuotedRowsFromAnEventMessage(): void
    {
        $event = Event::createEvent();
        $event->setMessage(
            "not saved: %reason%\nDETAIL:  Failing row contains (asthma).",
            [],
            "not saved: duplicate\nDETAIL:  Failing row contains (asthma).",
        );

        $scrubbed = UrlRedactor::scrub($event);

        self::assertSame('not saved: %reason%', $scrubbed->getMessage());
        self::assertSame('not saved: duplicate', $scrubbed->getMessageFormatted());
    }

    public function testCutsQuotedRowsFromALogBodyAndAttributes(): void
    {
        $log = new Log(1.0, 'trace', LogLevel::info(), "not saved\nDETAIL:  Failing row contains (asthma).");
        $log->setAttribute('error', "duplicate\nDETAIL:  Failing row contains (asthma).");

        $scrubbed = UrlRedactor::scrubLog($log);

        self::assertSame('not saved', $scrubbed->getBody());
        self::assertSame('duplicate', $scrubbed->attributes()->get('error')?->getValue());
    }

    public function testCutsQuotedRowsFromNestedExtra(): void
    {
        $event = Event::createEvent();
        $event->setExtra([
            'monolog.context' => [
                'message' => "not saved\nDETAIL:  Failing row contains (asthma).",
                'code' => 23502,
            ],
        ]);

        self::assertSame(
            ['monolog.context' => ['message' => 'not saved', 'code' => 23502]],
            UrlRedactor::scrub($event)->getExtra(),
        );
    }

    private function scrubBody(mixed $body): mixed
    {
        $event = Event::createEvent();
        $event->setRequest(['data' => $body]);

        return UrlRedactor::scrub($event)->getRequest()['data'];
    }
}
