<?php

declare(strict_types=1);

namespace kissj\Middleware;

use kissj\Authorization\RefusalException;
use kissj\Event\Event;
use kissj\FlashMessages\FlashMessagesBySession;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as ResponseHandler;

class WebRefusalMiddleware extends BaseMiddleware
{
    public function __construct(
        private readonly FlashMessagesBySession $flashMessages,
    ) {
    }

    public function process(Request $request, ResponseHandler $handler): Response
    {
        try {
            return $handler->handle($request);
        } catch (RefusalException $exception) {
            $refusal = $exception->refusal;
            $this->flashMessages->add(
                $refusal->reason->severity(),
                $refusal->reason->translationKey(),
                $refusal->translationParams,
            );

            if ($this->tryGetEvent($request) instanceof Event) {
                return $this->createRedirectResponse($request, 'landing');
            }

            return $this->createRedirectResponse($request, 'eventList');
        }
    }
}
