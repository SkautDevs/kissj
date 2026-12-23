<?php

declare(strict_types=1);

namespace Tests\Unit\Middleware;

use kissj\Middleware\PhoneDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

class PhoneDetectorTest extends TestCase
{
    private const string IPHONE_SAFARI = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) '
        . 'AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Mobile/15E148 Safari/604.1';
    private const string ANDROID_PHONE_CHROME = 'Mozilla/5.0 (Linux; Android 10; K) '
        . 'AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Mobile Safari/537.36';
    private const string ANDROID_PHONE_FIREFOX = 'Mozilla/5.0 (Android 15; Mobile; rv:143.0) '
        . 'Gecko/143.0 Firefox/143.0';
    private const string ANDROID_TABLET_CHROME = 'Mozilla/5.0 (Linux; Android 10; K) '
        . 'AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36';
    private const string IPAD_SAFARI = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) '
        . 'AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Safari/605.1.15';
    private const string OLD_IPAD_SAFARI = 'Mozilla/5.0 (iPad; CPU OS 12_5 like Mac OS X) '
        . 'AppleWebKit/605.1.15 (KHTML, like Gecko) Version/12.1.2 Mobile/15E148 Safari/604.1';
    private const string WINDOWS_CHROME = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) '
        . 'AppleWebKit/537.36 (KHTML, like Gecko) Chrome/141.0.0.0 Safari/537.36';
    private const string LINUX_FIREFOX = 'Mozilla/5.0 (X11; Linux x86_64; rv:143.0) Gecko/20100101 Firefox/143.0';

    #[DataProvider('detectionProvider')]
    public function testDetection(string $userAgent, ?string $clientHint, bool $expected): void
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/')
            ->withHeader('User-Agent', $userAgent);
        if ($clientHint !== null) {
            $request = $request->withHeader('Sec-CH-UA-Mobile', $clientHint);
        }

        self::assertSame($expected, (new PhoneDetector())->isPhone($request));
    }

    /**
     * @return iterable<string, array{string, ?string, bool}>
     */
    public static function detectionProvider(): iterable
    {
        yield 'iPhone Safari' => [self::IPHONE_SAFARI, null, true];
        yield 'Chrome on an Android phone' => [self::ANDROID_PHONE_CHROME, '?1', true];
        yield 'Firefox on an Android phone' => [self::ANDROID_PHONE_FIREFOX, null, true];
        yield 'Chrome on an Android tablet' => [self::ANDROID_TABLET_CHROME, '?0', false];
        yield 'iPad Safari' => [self::IPAD_SAFARI, null, false];
        yield 'old iPad Safari' => [self::OLD_IPAD_SAFARI, null, false];
        yield 'Chrome on Windows' => [self::WINDOWS_CHROME, '?0', false];
        yield 'Firefox on Linux' => [self::LINUX_FIREFOX, null, false];
        yield 'the hint decides against a phone' => [self::IPHONE_SAFARI, '?0', false];
        yield 'the hint decides for a phone' => [self::WINDOWS_CHROME, '?1', true];
        yield 'junk hint' => [self::IPHONE_SAFARI, 'junk', false];
        yield 'empty user agent' => ['', null, false];
    }
}
