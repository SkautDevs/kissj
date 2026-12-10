<?php

namespace kissj\Middleware;

use kissj\Authorization\AccessRefusal;
use kissj\Authorization\RefusalException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as ResponseHandler;
use Psr\Log\LoggerInterface;

class PaidCancelledStatusOnlyMiddleware extends BaseMiddleware
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    public function process(Request $request, ResponseHandler $handler): Response
    {
        $user = $this->getUser($request);
        if ($user->status->isPaidOrCancelled() === false) {
            $this->logger->warning(
                'User is trying to access "paid or cancelled only" route without paid or cancelled status',
                ['email' => $user->email, 'status' => $user->status->value],
            );

            throw new RefusalException(AccessRefusal::PaidOrCancelledStatusRequired);
        }

        return $handler->handle($request);
    }
}
