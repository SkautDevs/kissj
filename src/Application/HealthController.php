<?php

declare(strict_types=1);

namespace kissj\Application;

use kissj\AbstractController;
use kissj\Event\EventRepository;
use OpenApi\Spec as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Throwable;

class HealthController extends AbstractController
{
    public function __construct(
        private readonly EventRepository $eventRepository,
    ) {
    }

    #[OA\Operation\Get(
        path: '/v3/kissj/health',
        operationId: 'health',
        summary: 'Reports whether the application can reach its database.',
        tags: ['public'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The database answers.',
                content: new OA\Schema(ref: HealthStatusDTO::class),
            ),
            new OA\Response(
                response: 500,
                description: 'The database ping failed.',
                content: new OA\Schema(ref: HealthStatusDTO::class),
            ),
        ],
        security: [],
    )]
    public function check(Response $response): Response
    {
        try {
            $this->eventRepository->countBy([]);
        } catch (Throwable $throwable) {
            $this->logger->error('Healthcheck database ping failed', ['exception' => $throwable]);

            return $this->getResponseWithJson($response, new HealthStatusDTO('error'), 500);
        }

        return $this->getResponseWithJson($response, new HealthStatusDTO('ok'));
    }
}
