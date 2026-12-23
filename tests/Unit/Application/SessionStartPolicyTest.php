<?php

declare(strict_types=1);

namespace Tests\Unit\Application;

use kissj\Application\SessionStartPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SessionStartPolicyTest extends TestCase
{
    #[DataProvider('uris')]
    public function testOnlyImageAndDealRoutesAreSessionless(string $uri, bool $expected): void
    {
        self::assertSame($expected, SessionStartPolicy::isSessionless($uri));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function uris(): array
    {
        $filename = str_repeat('a1', 16);
        $token = str_repeat('c3', 32);

        return [
            'full image' => ['/v3/programme/image/' . $filename, true],
            'thumb' => ['/v3/programme/image/' . $filename . '/thumb', true],
            'with query' => ['/v3/programme/image/' . $filename . '?v=1', true],
            'behind a base path' => ['/kissj/v3/programme/image/' . $filename, true],
            'programme list' => ['/v3/programme/list', false],
            'short filename' => ['/v3/programme/image/' . str_repeat('a', 31), false],
            'uppercase filename' => ['/v3/programme/image/' . str_repeat('A1', 16), false],
            'admin image' => ['/v2/event/x/admin/programmes/5/image', false],
            'empty' => ['', false],
            'below thumb' => ['/v3/programme/image/' . $filename . '/thumb/x', false],
            'deal read' => ['/v3/deal/' . $token, true],
            'deal completion' => ['/v3/deal/' . $token . '/completion', true],
            'deal behind a base path' => ['/kissj/v3/deal/' . $token, true],
            'deal without a token' => ['/v3/deal/', false],
            'below deal completion' => ['/v3/deal/' . $token . '/completion/x', false],
            'pairing poll' => ['/v3/device/pairing/poll', false],
            'login exchange' => ['/v3/device/login/exchange', false],
            'admin deal mark' => ['/v2/event/x/admin/5/setDealAsDone/sfh', false],
        ];
    }
}
