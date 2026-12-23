<?php

declare(strict_types=1);

namespace kissj\Middleware;

use Psr\Http\Message\ServerRequestInterface;

readonly class PhoneDetector
{
    private const string CLIENT_HINT_HEADER = 'Sec-CH-UA-Mobile';
    private const string CLIENT_HINT_PHONE = '?1';

    public function isPhone(ServerRequestInterface $request): bool
    {
        if ($request->hasHeader(self::CLIENT_HINT_HEADER)) {
            return $request->getHeaderLine(self::CLIENT_HINT_HEADER) === self::CLIENT_HINT_PHONE;
        }

        $userAgent = $request->getHeaderLine('User-Agent');

        // an old iPad says Mobile too, and a tablet gets the page of a computer
        return str_contains($userAgent, 'Mobi') && !str_contains($userAgent, 'iPad');
    }
}
