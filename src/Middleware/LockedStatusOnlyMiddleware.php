<?php

declare(strict_types=1);

namespace kissj\Middleware;

use kissj\Authorization\AccessRefusal;
use kissj\Authorization\RefusalException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as ResponseHandler;
use Psr\Log\LoggerInterface;

class LockedStatusOnlyMiddleware extends BaseMiddleware
{
    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    public function process(Request $request, ResponseHandler $handler): Response
    {
        $user = $this->getUser($request);
        if ($user->status->isLocked() === false) {
            $this->logger->warning(
                'User tried to access after-lock edit without locked status',
                ['email' => $user->email, 'status' => $user->status->value],
            );

            throw new RefusalException(AccessRefusal::LockedStatusRequired);
        }

        return $handler->handle($request);
    }
}
