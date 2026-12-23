<?php

declare(strict_types=1);

namespace Tests\Unit\Middleware;

use kissj\Middleware\ContentSecurityPolicy;
use kissj\Telemetry\Sentry\SecurityReportUri;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Sentry\Options;
use Slim\Psr7\Factory\ServerRequestFactory;

class ContentSecurityPolicyTest extends TestCase
{
    private const string DIRECTIVES = "default-src 'self'; "
        . "font-src 'self' https://cdn.skauting.cz/ https://fonts.gstatic.com/; "
        . "img-src 'self' https://is.skaut.cz/; "
        . "style-src-elem 'self' https://fonts.googleapis.com/; "
        . "style-src-attr 'unsafe-inline'";

    public function testPolicyReportsToSentryWhenADsnIsSet(): void
    {
        $request = $this->createRequest('http://kissj.net/v2/event/x/dashboard')
            ->withHeader('Referer', 'http://kissj.net/v2/event/x/participant/show');

        self::assertSame(
            self::DIRECTIVES . '; report-uri https://o123.ingest.sentry.io/api/456/security/'
                . '?sentry_key=publickey&sentry_environment=PROD&sentry_release=kissj%40abc123',
            $this->createPolicyWithDsn()->getHeaderValue($request),
        );
    }

    public function testPolicyHasNoReportDirectiveWithoutADsn(): void
    {
        $policy = new ContentSecurityPolicy(new SecurityReportUri(new Options(['dsn' => null])));

        self::assertSame(
            self::DIRECTIVES,
            $policy->getHeaderValue($this->createRequest('http://kissj.net/v2/event/x/dashboard')),
        );
    }

    public function testPolicyWithDataImagesDiffersOnlyInTheImageSources(): void
    {
        $request = $this->createRequest('http://kissj.net/v2/event/x/participant/appLogin');
        $policy = $this->createPolicyWithDsn();

        self::assertSame(
            str_replace(
                "img-src 'self' https://is.skaut.cz/;",
                "img-src 'self' https://is.skaut.cz/ data:;",
                $policy->getHeaderValue($request),
            ),
            $policy->getHeaderValueWithDataImages($request),
        );
        self::assertStringContainsString(' data:;', $policy->getHeaderValueWithDataImages($request));
    }

    public function testPolicyHasNoReportDirectiveForALoginTokenInTheUrl(): void
    {
        $request = $this->createRequest('http://kissj.net/v2/event/x/login?ot_token=fishy-yale-expensive-jake');

        self::assertSame(self::DIRECTIVES, $this->createPolicyWithDsn()->getHeaderValue($request));
    }

    public function testPolicyHasNoReportDirectiveForALoginTokenInTheReferrer(): void
    {
        $request = $this->createRequest('http://kissj.net/v2/event/x/dashboard')
            ->withHeader('Referer', 'http://kissj.net/v2/event/x/login?ot_token=fishy-yale-expensive-jake');

        self::assertSame(self::DIRECTIVES, $this->createPolicyWithDsn()->getHeaderValue($request));
    }

    public function testPolicyHasNoReportDirectiveForALoginLink(): void
    {
        $request = $this->createRequest('http://kissj.net/v2/event/x/tryLogin/82a97187f09d55218e59bd91188262e4');

        self::assertSame(self::DIRECTIVES, $this->createPolicyWithDsn()->getHeaderValue($request));
    }

    private function createPolicyWithDsn(): ContentSecurityPolicy
    {
        return new ContentSecurityPolicy(new SecurityReportUri(new Options([
            'dsn' => 'https://publickey@o123.ingest.sentry.io/456',
            'environment' => 'PROD',
            'release' => 'kissj@abc123',
        ])));
    }

    private function createRequest(string $uri): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', $uri);
    }
}
