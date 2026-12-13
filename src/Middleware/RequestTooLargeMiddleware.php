<?php

declare(strict_types=1);

namespace kissj\Middleware;

use kissj\Authorization\RefusalException;
use kissj\FileHandler\UploadRefusal;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as ResponseHandler;

class RequestTooLargeMiddleware extends BaseMiddleware
{
    public function process(Request $request, ResponseHandler $handler): Response
    {
        $postMaxSize = ini_parse_quantity((string)ini_get('post_max_size'));
        if ($this->isBodyDropped($request, $postMaxSize)) {
            throw new RefusalException(
                UploadRefusal::RequestTooLarge,
                ['%max%' => max(1, intdiv($postMaxSize, 1_048_576)) . ' MB'],
            );
        }

        return $handler->handle($request);
    }

    private function isBodyDropped(Request $request, int $postMaxSize): bool
    {
        $parsedBody = $request->getParsedBody();

        return $request->getMethod() === 'POST'
            && ($parsedBody === null || $parsedBody === [])
            && $postMaxSize > 0
            && (int)$request->getHeaderLine('Content-Length') > $postMaxSize;
    }
}
