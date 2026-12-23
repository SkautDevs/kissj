<?php

declare(strict_types=1);

namespace kissj\Middleware;

use kissj\Telemetry\Sentry\SecurityReportUri;
use Psr\Http\Message\ServerRequestInterface;

readonly class ContentSecurityPolicy
{
    private const string IMAGE_DIRECTIVE = "img-src 'self' https://is.skaut.cz/";

    private const array DIRECTIVES = [
        "default-src 'self'",
        "font-src 'self' https://cdn.skauting.cz/ https://fonts.gstatic.com/",
        self::IMAGE_DIRECTIVE,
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

    /** For a page that shows an image which must not be reachable under a URL of its own */
    public function getHeaderValueWithDataImages(ServerRequestInterface $request): string
    {
        return str_replace(self::IMAGE_DIRECTIVE, self::IMAGE_DIRECTIVE . ' data:', $this->getHeaderValue($request));
    }
}
