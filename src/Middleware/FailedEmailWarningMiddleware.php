<?php

declare(strict_types=1);

namespace kissj\Middleware;

use kissj\FlashMessages\FlashMessagesBySession;
use kissj\Mailer\FailedEmails;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as ResponseHandler;

class FailedEmailWarningMiddleware extends BaseMiddleware
{
    public function __construct(
        private readonly FailedEmails $failedEmails,
        private readonly FlashMessagesBySession $flashMessages,
    ) {
    }

    public function process(Request $request, ResponseHandler $handler): Response
    {
        $response = $handler->handle($request);

        if ($this->failedEmails->isEmpty() === false) {
            $this->flashMessages->warning('flash.warning.emailNotSent');
        }

        return $response;
    }
}
