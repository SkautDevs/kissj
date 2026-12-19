<?php

declare(strict_types=1);

namespace kissj\Telemetry\Sentry;

use Psr\Http\Message\ServerRequestInterface;
use Sentry\Options;

readonly class SecurityReportUri
{
    public function __construct(private Options $options)
    {
    }

    public function get(ServerRequestInterface $request): ?string
    {
        $dsn = $this->options->getDsn();
        if (
            $dsn === null
            || $this->carriesSecret((string)$request->getUri())
            || $this->carriesSecret($request->getHeaderLine('Referer'))
        ) {
            return null;
        }

        return $dsn->getCspReportEndpointUrl()
            . '&sentry_environment=' . rawurlencode((string)$this->options->getEnvironment())
            . '&sentry_release=' . rawurlencode((string)$this->options->getRelease());
    }

    private function carriesSecret(string $url): bool
    {
        return UrlRedactor::redact($url) !== $url;
    }
}
