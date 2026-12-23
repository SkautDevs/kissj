<?php

declare(strict_types=1);

namespace Tests\Functional;

use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use Tests\AppTestCase;

class PhoneDetectionMiddlewareTest extends AppTestCase
{
    private const string LOGIN_PATH = '/v2/event/test-event-slug/login';
    private const string IPHONE_USER_AGENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_5 like Mac OS X) '
        . 'AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.5 Mobile/15E148 Safari/604.1';

    public function testTheTemplatesKnowAPhone(): void
    {
        $request = $this->createRequest(self::LOGIN_PATH)->withHeader('User-Agent', self::IPHONE_USER_AGENT);

        self::assertTrue($this->isPhoneInTemplatesAfter($request));
    }

    public function testTheTemplatesKnowAComputer(): void
    {
        self::assertFalse($this->isPhoneInTemplatesAfter($this->createRequest(self::LOGIN_PATH)));
    }

    private function isPhoneInTemplatesAfter(ServerRequestInterface $request): mixed
    {
        $app = $this->getTestApp();
        $response = $app->handle($request);
        self::assertSame(200, $response->getStatusCode());

        $globals = $this->getService($app, Twig::class)->getEnvironment()->getGlobals();
        self::assertArrayHasKey('isPhone', $globals);

        return $globals['isPhone'];
    }
}
