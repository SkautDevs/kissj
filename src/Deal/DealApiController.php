<?php

declare(strict_types=1);

namespace kissj\Deal;

use kissj\AbstractController;
use kissj\Authorization\DTO\ApiErrorDTO;
use kissj\Deal\DTO\DealApiDTO;
use OpenApi\Spec as OA;
use Psr\Http\Message\ResponseInterface as Response;

class DealApiController extends AbstractController
{
    public function __construct(
        private readonly DealService $dealService,
    ) {
    }

    #[OA\Operation\Get(
        path: '/v3/deal/{token}',
        operationId: 'deal-api-read',
        summary: 'Gets a deal of a participant by its token.',
        description: 'Use the token from the link to the deal. The token is the only credential and never expires.',
        tags: ['deal'],
        parameters: [
            new OA\Parameter\Path(
                name: 'token',
                description: 'Token of the deal, taken from the link to the deal.',
                schema: new OA\Schema(type: 'string'),
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The deal, its event and the name of its participant.',
                content: new OA\Schema(ref: DealApiDTO::class),
            ),
            new OA\Response(
                response: 404,
                description: 'unknownToken: no deal has this token.',
                content: new OA\Schema(ref: ApiErrorDTO::class),
            ),
        ],
        security: [],
    )]
    public function read(Response $response, string $token): Response
    {
        return $this->getResponseWithJson($response, $this->presentDeal($this->dealService->getByToken($token)));
    }

    #[OA\Operation\Post(
        path: '/v3/deal/{token}/completion',
        operationId: 'deal-api-complete',
        summary: 'Marks a deal of a participant as done by its token.',
        description: 'The request has no body. It can be repeated: a deal that is done already stays as it is and'
            . ' keeps the time of its first completion.',
        tags: ['deal'],
        parameters: [
            new OA\Parameter\Path(
                name: 'token',
                description: 'Token of the deal, taken from the link to the deal.',
                schema: new OA\Schema(type: 'string'),
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The deal is done.',
                content: new OA\Schema(ref: DealApiDTO::class),
            ),
            new OA\Response(
                response: 404,
                description: 'unknownToken: no deal has this token.',
                content: new OA\Schema(ref: ApiErrorDTO::class),
            ),
        ],
        security: [],
    )]
    public function complete(Response $response, string $token): Response
    {
        return $this->getResponseWithJson($response, $this->presentDeal($this->dealService->complete($token)));
    }

    private function presentDeal(Deal $deal): DealApiDTO
    {
        return new DealApiDTO(
            $deal->slug,
            $deal->participant->getUserButNotNull()->event->readableName,
            $deal->participant->getPreferredName(),
            $deal->isDone,
        );
    }
}
