<?php

declare(strict_types=1);

namespace kissj\Middleware;

use kissj\Telemetry\Sentry\SecurityReportUri;
use Psr\Http\Message\ServerRequestInterface;

readonly class ContentSecurityPolicy
{
    private const array DIRECTIVES = [
        "default-src 'self'",
        "font-src 'self' https://cdn.skauting.cz/ https://fonts.gstatic.com/",
        "img-src 'self' https://is.skaut.cz/",
        "style-src-elem 'self' https://fonts.googleapis.com/",
        "style-src-attr 'unsafe-inline'",
    ];

    public function __construct(private SecurityReportUri $securityReportUri)
    {
    }

    public function getHeaderValue(ServerRequestInterface $request): string
    {
        $reportUri = $this->securityReportUri->get($request);
        if ($reportUri === null) {
            return implode('; ', self::DIRECTIVES);
        }

        return implode('; ', [...self::DIRECTIVES, 'report-uri ' . $reportUri]);
    }
}
