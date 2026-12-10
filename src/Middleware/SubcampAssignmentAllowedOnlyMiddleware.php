<?php

declare(strict_types=1);

namespace kissj\Middleware;

use kissj\Authorization\AccessRefusal;
use kissj\Authorization\RefusalException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as ResponseHandler;

class SubcampAssignmentAllowedOnlyMiddleware extends BaseMiddleware
{
    public function process(Request $request, ResponseHandler $handler): Response
    {
        if ($this->tryGetEvent($request)?->getEventType()->isSubcampAssignmentAllowed() === false) {
            throw new RefusalException(AccessRefusal::SubcampAssignmentNotAllowed);
        }

        return $handler->handle($request);
    }
}
