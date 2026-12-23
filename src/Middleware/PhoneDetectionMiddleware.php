<?php

declare(strict_types=1);

namespace kissj\Middleware;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as ResponseHandler;
use Slim\Views\Twig;

class PhoneDetectionMiddleware extends BaseMiddleware
{
    public function __construct(
        private readonly Twig $view,
        private readonly PhoneDetector $phoneDetector,
    ) {
    }

    public function process(Request $request, ResponseHandler $handler): Response
    {
        $this->view->getEnvironment()->addGlobal('isPhone', $this->phoneDetector->isPhone($request));

        return $handler->handle($request);
    }
}
