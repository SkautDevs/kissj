<?php

namespace kissj\Middleware;

use kissj\Authorization\AccessRefusal;
use kissj\Authorization\RefusalException;
use kissj\User\UserStatus;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as ResponseHandler;

class PaidStatusOnlyMiddleware extends BaseMiddleware
{
    public function process(Request $request, ResponseHandler $handler): Response
    {
        if ($this->getUser($request)->status !== UserStatus::Paid) {
            throw new RefusalException(AccessRefusal::PaidStatusRequired);
        }

        return $handler->handle($request);
    }
}
