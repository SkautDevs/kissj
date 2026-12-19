<?php

declare(strict_types=1);

namespace Tests\Functional;

use Tests\AppTestCase;

class ContentSecurityPolicyHeaderTest extends AppTestCase
{
    private const string DIRECTIVES = "default-src 'self'; "
        . "font-src 'self' https://cdn.skauting.cz/ https://fonts.gstatic.com/; "
        . "img-src 'self' https://is.skaut.cz/; "
        . "style-src-elem 'self' https://fonts.googleapis.com/; "
        . "style-src-attr 'unsafe-inline'";

    public function testPageCarriesThePolicyAsAHeaderOnly(): void
    {
        $response = $this->getTestApp()->handle($this->createRequest('/v2/event/test-event-slug/login'));

        self::assertSame(self::DIRECTIVES, $response->getHeaderLine('Content-Security-Policy'));
        self::assertStringNotContainsString('http-equiv="Content-Security-Policy"', (string)$response->getBody());
    }

    public function testApiResponseCarriesNoPolicy(): void
    {
        $response = $this->getTestApp()->handle($this->createRequest('/v3/kissj/health'));

        self::assertFalse($response->hasHeader('Content-Security-Policy'));
    }
}
