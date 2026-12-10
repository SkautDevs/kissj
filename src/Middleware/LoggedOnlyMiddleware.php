<?php

namespace kissj\Middleware;

use kissj\Authorization\AccessRefusal;
use kissj\Authorization\RefusalException;
use kissj\User\UserService;
use LogicException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as ResponseHandler;

class LoggedOnlyMiddleware extends BaseMiddleware
{
    public function __construct(
        private readonly UserService $userService,
    ) {
    }

    public function process(Request $request, ResponseHandler $handler): Response
    {
        $user = $this->tryGetUser($request);
        if ($user === null) {
            throw new RefusalException(AccessRefusal::NotLogged);
        }

        $event = $this->tryGetEvent($request);
        if ($event === null) {
            throw new LogicException('Cannot get event from request');
        }

        if ($user->event->id !== $event->id) {
            $this->userService->logoutUser();

            throw new RefusalException(AccessRefusal::WrongEvent);
        }

        return $handler->handle($request);
    }
}
