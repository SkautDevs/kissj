<?php

declare(strict_types=1);

namespace Tests\Unit\Middleware;

use kissj\Middleware\ContentSecurityPolicy;
use kissj\Middleware\ContentSecurityPolicyMiddleware;
use kissj\Telemetry\Sentry\SecurityReportUri;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Sentry\Options;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

class ContentSecurityPolicyMiddlewareTest extends TestCase
{
    private const string DIRECTIVES = "default-src 'self'; "
        . "font-src 'self' https://cdn.skauting.cz/ https://fonts.gstatic.com/; "
        . "img-src 'self' https://is.skaut.cz/; "
        . "style-src-elem 'self' https://fonts.googleapis.com/; "
        . "style-src-attr 'unsafe-inline'";

    public function testPageWithoutContentTypeGetsThePolicy(): void
    {
        $response = $this->process(new Response());

        self::assertSame(self::DIRECTIVES, $response->getHeaderLine('Content-Security-Policy'));
    }

    public function testHtmlContentTypeGetsThePolicy(): void
    {
        $response = $this->process((new Response())->withHeader('Content-Type', 'text/html; charset=utf-8'));

        self::assertSame(self::DIRECTIVES, $response->getHeaderLine('Content-Security-Policy'));
    }

    public function testHtmlContentTypeIsMatchedCaseInsensitively(): void
    {
        $response = $this->process((new Response())->withHeader('Content-Type', 'Text/HTML; charset=UTF-8'));

        self::assertSame(self::DIRECTIVES, $response->getHeaderLine('Content-Security-Policy'));
    }

    public function testJsonResponseGetsNoPolicy(): void
    {
        $response = $this->process((new Response())->withHeader('Content-Type', 'application/json'));

        self::assertFalse($response->hasHeader('Content-Security-Policy'));
    }

    public function testPdfResponseGetsNoPolicy(): void
    {
        $response = $this->process((new Response())->withHeader('Content-Type', 'application/pdf'));

        self::assertFalse($response->hasHeader('Content-Security-Policy'));
    }

    public function testExistingPolicyIsKept(): void
    {
        $response = $this->process((new Response())->withHeader('Content-Security-Policy', "script-src 'none'"));

        self::assertSame(["script-src 'none'"], $response->getHeader('Content-Security-Policy'));
    }

    public function testPolicyIsDecidedForTheRequest(): void
    {
        $policy = new ContentSecurityPolicy(new SecurityReportUri(new Options([
            'dsn' => 'https://publickey@o123.ingest.sentry.io/456',
        ])));
        $request = (new ServerRequestFactory())->createServerRequest(
            'GET',
            'http://kissj.net/v2/event/x/login?ot_token=fishy-yale-expensive-jake',
        );

        $response = $this->process(new Response(), $policy, $request);

        self::assertSame(self::DIRECTIVES, $response->getHeaderLine('Content-Security-Policy'));
    }

    private function process(
        ResponseInterface $prepared,
        ?ContentSecurityPolicy $policy = null,
        ?ServerRequestInterface $request = null,
    ): ResponseInterface {
        $handler = new class ($prepared) implements RequestHandlerInterface {
            public function __construct(private readonly ResponseInterface $response)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };

        return (new ContentSecurityPolicyMiddleware(
            $policy ?? new ContentSecurityPolicy(new SecurityReportUri(new Options(['dsn' => null]))),
        ))->process($request ?? (new ServerRequestFactory())->createServerRequest('GET', '/'), $handler);
    }
}
