<?php

declare(strict_types=1);

namespace kissj\Middleware;

use kissj\Authorization\DTO\ApiErrorDTO;
use kissj\Authorization\RefusalException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as ResponseHandler;
use Slim\Psr7\Response as SlimResponse;
use Symfony\Contracts\Translation\TranslatorInterface;

class ApiRefusalMiddleware extends BaseMiddleware
{
    public function __construct(
        private readonly TranslatorInterface $translator,
    ) {
    }

    public function process(Request $request, ResponseHandler $handler): Response
    {
        try {
            return $handler->handle($request);
        } catch (RefusalException $exception) {
            $reason = $exception->refusal->reason;
            $response = new SlimResponse($reason->httpStatus());
            $response->getBody()->write(json_encode(
                new ApiErrorDTO(
                    $reason->code(),
                    $this->translator->trans($reason->translationKey(), $exception->refusal->translationParams),
                ),
                JSON_THROW_ON_ERROR,
            ));

            return $response->withHeader('Content-Type', 'application/json');
        }
    }
}
