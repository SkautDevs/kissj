<?php

namespace kissj\Middleware;

use kissj\Authorization\AccessRefusal;
use kissj\Authorization\RefusalException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as ResponseHandler;

class NonLoggedOnlyMiddleware extends BaseMiddleware
{
    public function process(Request $request, ResponseHandler $handler): Response
    {
        if ($this->tryGetUser($request) !== null) {
            throw new RefusalException(AccessRefusal::LoggedIn);
        }

        return $handler->handle($request);
    }
}
