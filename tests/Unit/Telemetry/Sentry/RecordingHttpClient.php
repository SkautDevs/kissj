<?php

declare(strict_types=1);

namespace Tests\Unit\Telemetry\Sentry;

use Sentry\HttpClient\HttpClientInterface;
use Sentry\HttpClient\Request;
use Sentry\HttpClient\Response;
use Sentry\Options;

class RecordingHttpClient implements HttpClientInterface
{
    /** @var list<string> */
    public array $sentBodies = [];

    public function sendRequest(Request $request, Options $options): Response
    {
        $this->sentBodies[] = (string) $request->getStringBody();

        return new Response(200, [], '');
    }
}
