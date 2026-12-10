<?php

namespace kissj\Middleware;

use kissj\Authorization\AccessRefusal;
use kissj\Authorization\RefusalException;
use kissj\User\UserStatus;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as ResponseHandler;
use Psr\Log\LoggerInterface;

class OpenStatusOnlyMiddleware extends BaseMiddleware
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    public function process(Request $request, ResponseHandler $handler): Response
    {
        $user = $this->getUser($request);
        if ($user->status !== UserStatus::Open) {
            $this->logger->warning(
                'User is trying to change data without open status',
                ['email' => $user->email, 'status' => $user->status->value],
            );

            throw new RefusalException(AccessRefusal::OpenStatusRequired);
        }

        return $handler->handle($request);
    }
}
