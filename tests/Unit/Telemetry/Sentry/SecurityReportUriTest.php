<?php

declare(strict_types=1);

namespace Tests\Unit\Telemetry\Sentry;

use kissj\Telemetry\Sentry\SecurityReportUri;
use PHPUnit\Framework\TestCase;
use Sentry\Options;
use Slim\Psr7\Factory\ServerRequestFactory;

class SecurityReportUriTest extends TestCase
{
    public function testAddressCarriesTheEnvironmentAndTheRelease(): void
    {
        $reportUri = new SecurityReportUri(new Options([
            'dsn' => 'https://publickey@o123.ingest.sentry.io/456',
            'environment' => 'PROD',
            'release' => 'kissj@abc123',
        ]));

        self::assertSame(
            'https://o123.ingest.sentry.io/api/456/security/'
                . '?sentry_key=publickey&sentry_environment=PROD&sentry_release=kissj%40abc123',
            $reportUri->get(
                (new ServerRequestFactory())->createServerRequest('GET', 'http://kissj.net/v2/event/x/dashboard'),
            ),
        );
    }

    public function testNoAddressWithoutADsn(): void
    {
        $reportUri = new SecurityReportUri(new Options(['dsn' => null]));

        self::assertNull(
            $reportUri->get(
                (new ServerRequestFactory())->createServerRequest('GET', 'http://kissj.net/v2/event/x/dashboard'),
            ),
        );
    }
}
