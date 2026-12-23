<?php

declare(strict_types=1);

namespace Tests\Unit\Telemetry\Sentry;

use kissj\Middleware\DeviceSessionMiddleware;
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
    private const string LOGIN_TOKEN = '5f1e0d9c8b7a69785f1e0d9c8b7a69785f1e0d9c8b7a69785f1e0d9c8b7a6978';
    private const string ENTRY_CODE = '0b1c7a52-6f0e-4c58-9d3e-2a4b8c1d9e77';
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

    #[DataProvider('deviceSessionHeaderNames')]
    public function testScrubsTheDeviceSessionHeaderInBothStringAndArrayShapes(string $headerName): void
    {
        $token = str_repeat('0123456789abcdef', 4);

        foreach ([[$token, UrlRedactor::REDACTED], [[$token, $token], UrlRedactor::REDACTED]] as [$value, $expected]) {
            $event = Event::createEvent();
            $event->setRequest(['headers' => [
                'Accept' => 'application/json',
                $headerName => $value,
                'X-Other' => [$token],
            ]]);

            self::assertSame(
                ['Accept' => 'application/json', $headerName => $expected, 'X-Other' => [$token]],
                UrlRedactor::scrub($event)->getRequest()['headers'],
            );
        }
    }

    /** @return array<string, array{string}> */
    public static function deviceSessionHeaderNames(): array
    {
        return [
            'as declared' => [DeviceSessionMiddleware::HEADER],
            'lower case' => [strtolower(DeviceSessionMiddleware::HEADER)],
            'upper case' => [strtoupper(DeviceSessionMiddleware::HEADER)],
        ];
    }

    public function testRedactsEntryCode(): void
    {
        self::assertSame(
            'https://kissj.net/v3/entry/code/' . UrlRedactor::REDACTED . '?a=b',
            UrlRedactor::redact('https://kissj.net/v3/entry/code/' . self::ENTRY_CODE . '?a=b'),
        );
    }

    public function testRedactsOnlyTheEntryCodeInFreeText(): void
    {
        self::assertSame(
            'POST /v3/entry/code/' . UrlRedactor::REDACTED . ' HTTP/1.1',
            UrlRedactor::redact('POST /v3/entry/code/' . self::ENTRY_CODE . ' HTTP/1.1'),
        );
    }

    public function testRedactsJsonEscapedEntryCode(): void
    {
        $encoded = json_encode(['/v3/entry/code/' . self::ENTRY_CODE, 'kept']);
        self::assertIsString($encoded);

        self::assertSame(
            '["\\/v3\\/entry\\/code\\/' . UrlRedactor::REDACTED . '","kept"]',
            UrlRedactor::redact($encoded),
        );
    }

    public function testRedactingAnEntryCodeIsIdempotent(): void
    {
        $once = UrlRedactor::redact('/v3/entry/code/' . self::ENTRY_CODE);

        self::assertSame($once, UrlRedactor::redact($once));
    }

    public function testScrubsNestedExtra(): void
    {
        $event = Event::createEvent();
        $event->setExtra([
            'monolog.message' => 'Uncaught throwable',
            'monolog.extra' => ['url' => '/v3/entry/code/' . self::ENTRY_CODE, 'line' => 3],
        ]);

        self::assertSame(
            [
                'monolog.message' => 'Uncaught throwable',
                'monolog.extra' => ['url' => '/v3/entry/code/' . UrlRedactor::REDACTED, 'line' => 3],
            ],
            UrlRedactor::scrub($event)->getExtra(),
        );
    }

    #[DataProvider('secretBodyKeys')]
    public function testScrubsTheDeviceSecretsFromADecodedRequestBody(string $key): void
    {
        $event = Event::createEvent();
        $event->setRequest(['data' => [$key => self::LOGIN_TOKEN, 'tshirtSize' => 'XL']]);

        self::assertSame(
            [$key => '<redacted>', 'tshirtSize' => 'XL'],
            UrlRedactor::scrub($event)->getRequest()['data'],
        );
    }

    #[DataProvider('secretBodyKeys')]
    public function testScrubsTheDeviceSecretsFromARawJsonBodyAndKeepsTheRest(string $key): void
    {
        $event = Event::createEvent();
        $event->setRequest(['data' => '{"' . $key . '":"' . self::LOGIN_TOKEN . '","tshirtSize":"XL"}']);

        self::assertSame(
            [$key => '<redacted>', 'tshirtSize' => 'XL'],
            UrlRedactor::scrub($event)->getRequest()['data'],
        );
    }

    /** @return array<string, array{string}> */
    public static function secretBodyKeys(): array
    {
        return ['login token' => ['loginToken'], 'device code' => ['deviceCode']];
    }

    #[DataProvider('unreadableBodies')]
    public function testScrubsAnUnreadableBodyWhole(string $body): void
    {
        $event = Event::createEvent();
        $event->setRequest(['data' => $body, 'method' => 'POST']);

        self::assertSame(
            ['data' => '<redacted>', 'method' => 'POST'],
            UrlRedactor::scrub($event)->getRequest(),
        );
    }

    /** @return array<string, array{string}> */
    public static function unreadableBodies(): array
    {
        return [
            'broken JSON' => ['{"loginToken":"' . self::LOGIN_TOKEN . '"'],
            'cut in the token' => ['{"deviceCode":"' . substr(self::LOGIN_TOKEN, 0, 40)],
            'single quotes' => ["{'loginToken': '" . self::LOGIN_TOKEN . "'}"],
            'form encoded' => ['loginToken=' . self::LOGIN_TOKEN],
            'JSON string' => ['"' . self::LOGIN_TOKEN . '"'],
            'bare token' => [self::LOGIN_TOKEN],
        ];
    }

    #[DataProvider('loginAddresses')]
    public function testRedactsTheLoginTokenOfTheAppAddress(string $value, string $expected): void
    {
        self::assertSame($expected, UrlRedactor::redact($value));
        self::assertSame($expected, UrlRedactor::redact($expected), 'not idempotent');
    }

    /** @return array<string, array{string, string}> */
    public static function loginAddresses(): array
    {
        $address = 'https://app.example/obrok27/prihlaseni?kod=';
        $escaped = 'https:\/\/app.example\/obrok27\/prihlaseni?kod=';
        $token = self::LOGIN_TOKEN;
        $redacted = UrlRedactor::REDACTED;

        return [
            'address' => [$address . $token, $address . $redacted],
            'query alone' => ['kod=' . $token, 'kod=' . $redacted],
            'later parameter' => ['lang=cs&kod=' . $token . '&a=b', 'lang=cs&kod=' . $redacted . '&a=b'],
            'fragment' => [$address . $token . '#top', $address . $redacted . '#top'],
            'free text' => ["cannot encode \"$address$token\" as QR", "cannot encode \"$address$redacted\" as QR"],
            'json escaped' => ["{\"a\":\"$escaped$token\",\"b\":1}", "{\"a\":\"$escaped$redacted\",\"b\":1}"],
            'not a token' => ['?kod=abc123&a=b', '?kod=' . $redacted . '&a=b'],
            'other parameter' => ['?barkod=8594001', '?barkod=8594001'],
            'encoded whole' => ["next=prihlaseni%3Fkod%3D$token%26a", "next=prihlaseni%3Fkod%3D$redacted%26a"],
            'encoded in lower case' => ["prihlaseni%3fkod%3d$token", "prihlaseni%3fkod%3d$redacted"],
            'encoded equals sign' => ["prihlaseni?kod%3D$token", "prihlaseni?kod%3D$redacted"],
            'longer hex value' => ["prihlaseni%3Fkod%3D{$token}ab%26a", "prihlaseni%3Fkod%3D$redacted%26a"],
            'upper case name' => ["prihlaseni?KOD=$token", "prihlaseni?KOD=$redacted"],
            'upper case token' => ['?KOD=' . strtoupper($token), "?KOD=$redacted"],
            'json hex ampersand' => ["?a=b\\u0026kod=$token", "?a=b\\u0026kod=$redacted"],
            'html ampersand' => ["?a=b&amp;kod=$token", "?a=b&amp;kod=$redacted"],
            'after a space' => ["the query kod=$token failed", "the query kod=$redacted failed"],
            'after a quote' => ["query \"kod=$token\"", "query \"kod=$redacted\""],
        ];
    }

    /**
     * @param array<mixed> $body
     * @param array<mixed> $expected
     */
    #[DataProvider('oddlyShapedBodies')]
    public function testScrubsTheSecretsFromABodyOfAnyShape(array $body, array $expected): void
    {
        foreach ([$body, json_encode($body, JSON_THROW_ON_ERROR)] as $data) {
            $event = Event::createEvent();
            $event->setRequest(['data' => $data]);

            self::assertSame($expected, UrlRedactor::scrub($event)->getRequest()['data']);
        }
    }

    /** @return array<string, array{array<mixed>, array<mixed>}> */
    public static function oddlyShapedBodies(): array
    {
        $token = self::LOGIN_TOKEN;
        $address = 'https://app.example/obrok27/prihlaseni?kod=';

        return [
            'nested key' => [['a' => ['loginToken' => $token, 'b' => 1]], ['a' => '<redacted>']],
            'list' => [[['loginToken' => $token], 'text'], ['<redacted>', '<redacted>']],
            'another letter case' => [
                ['LoginToken' => $token, 'DEVICECODE' => $token],
                ['LoginToken' => '<redacted>', 'DEVICECODE' => '<redacted>'],
            ],
            'array under the key' => [['loginToken' => [$token]], ['loginToken' => '<redacted>']],
            'address in a safe field' => [
                ['action' => $address . $token, 'roles' => [$address . $token]],
                ['action' => $address . UrlRedactor::REDACTED, 'roles' => [$address . UrlRedactor::REDACTED]],
            ],
        ];
    }

    public function testABodyValueThatARuleFailsOnIsRedactedWhole(): void
    {
        $limit = ini_get('pcre.backtrack_limit');
        $jit = ini_get('pcre.jit');
        self::assertIsString($limit);
        self::assertIsString($jit);
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');

        try {
            $event = Event::createEvent();
            $event->setRequest(['data' => ['action' => 'https://app.example/prihlaseni?kod=' . self::LOGIN_TOKEN]]);
            $data = UrlRedactor::scrub($event)->getRequest()['data'];
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
            ini_set('pcre.jit', $jit);
        }

        self::assertSame(['action' => UrlRedactor::REDACTED], $data);
    }

    public function testScrubsTheLoginAddressFromAnExceptionMessage(): void
    {
        $event = Event::createEvent();
        $event->setExceptions([new ExceptionDataBag(
            new RuntimeException('No QR of https://app.example/obrok27/prihlaseni?kod=' . self::LOGIN_TOKEN),
        )]);

        self::assertSame(
            'No QR of https://app.example/obrok27/prihlaseni?kod=' . UrlRedactor::REDACTED,
            UrlRedactor::scrub($event)->getExceptions()[0]->getValue(),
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
