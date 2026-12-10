<?php

namespace kissj\Middleware;

use kissj\Authorization\AccessRefusal;
use kissj\Authorization\RefusalException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as ResponseHandler;

class OwnerTicketTransferAllowedOnlyMiddleware extends BaseMiddleware
{
    public function process(Request $request, ResponseHandler $handler): Response
    {
        $event = $this->tryGetEvent($request);
        if ($event === null || $event->isOwnerTicketTransferOpen()) {
            return $handler->handle($request);
        }

        if ($event->getEventType()->isOwnerTicketTransferAllowed()) {
            throw new RefusalException(AccessRefusal::OwnerTransferAfterEventStart);
        }

        throw new RefusalException(AccessRefusal::OwnerTransferNotAllowed);
    }
}
