<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Support\OpenApiResponseValidation;

class OpenApiResponseValidationTest extends TestCase
{
    public function testMatchingResponsePassesThroughUnchanged(): void
    {
        $response = $this->jsonResponse(200, '{"status":"ok"}');

        self::assertSame($response, $this->validate('GET', '/v3/kissj/health', $response));
        self::assertSame('{"status":"ok"}', $response->getBody()->getContents());
    }

    public function testWrongBodyIsRejected(): void
    {
        $this->expectRejection("Required property 'status' must be present");

        $this->validate('GET', '/v3/kissj/health', $this->jsonResponse(200, '{"state":"ok"}'));
    }

    public function testUnlistedStatusIsRejected(): void
    {
        $this->expectRejection('get,418');

        $this->validate('GET', '/v3/kissj/health', $this->jsonResponse(418, '{"status":"ok"}'));
    }

    public function testMissingContentTypeIsRejected(): void
    {
        $response = (new ResponseFactory())->createResponse(200);
        $response->getBody()->write('{"status":"ok"}');

        $this->expectRejection('Missing required header "Content-Type"');

        $this->validate('GET', '/v3/kissj/health', $response);
    }

    public function testRouteOutsideTheContractPassesThrough(): void
    {
        $response = $this->jsonResponse(418, 'anything');

        self::assertSame($response, $this->validate('GET', '/v3/not-in-contract', $response));
    }

    public function testPreflightPassesThrough(): void
    {
        $response = $this->jsonResponse(418, 'anything');

        self::assertSame($response, $this->validate('OPTIONS', '/v3/kissj/health', $response));
    }

    private function expectRejection(string $reason): void
    {
        $this->expectException(ExpectationFailedException::class);
        $this->expectExceptionMessageMatches(
            '~^GET /v3/kissj/health does not match api/openapi\.yaml: .*' . preg_quote($reason, '~') . '~s',
        );
    }

    private function validate(string $method, string $path, ResponseInterface $response): ResponseInterface
    {
        $handler = new class ($response) implements RequestHandlerInterface {
            public function __construct(private readonly ResponseInterface $response)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->response;
            }
        };

        return (new OpenApiResponseValidation())->process(
            (new ServerRequestFactory())->createServerRequest($method, $path),
            $handler,
        );
    }

    private function jsonResponse(int $status, string $body): ResponseInterface
    {
        $response = (new ResponseFactory())->createResponse($status)->withHeader('Content-Type', 'application/json');
        $response->getBody()->write($body);

        return $response;
    }
}
