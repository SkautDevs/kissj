<?php

declare(strict_types=1);

namespace kissj\Deal;

use kissj\AbstractController;
use kissj\Authorization\AllowContingentAdmins;
use kissj\Authorization\AllowIstAdmin;
use kissj\Participant\ParticipantRepository;
use OpenApi\Spec as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use kissj\Event\Event;

class DealController extends AbstractController
{
    public function __construct(
        private readonly DealRepository $dealRepository,
        private readonly ParticipantRepository $participantRepository,
    ) {
    }

    #[OA\Operation\Post(
        path: '/v3/deal',
        operationId: 'deal-catch-data-from-google-form',
        summary: 'Stores the answers of a Google Form submission as the data of a deal of a participant.',
        tags: ['deal'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\Schema(
                properties: [
                    new OA\Property(property: 'TIE code', schema: new OA\Schema(
                        description: 'TIE code of a participant of the event.',
                        type: 'string',
                    )),
                    new OA\Property(property: 'slug', schema: new OA\Schema(
                        description: 'Slug of the deal the form belongs to.',
                        type: 'string',
                    )),
                    new OA\Property(property: 'enoughPoints', schema: new OA\Schema(
                        description: 'Marks the deal done when true or missing, not done when false.',
                        type: 'boolean',
                    )),
                ],
                required: ['TIE code', 'slug'],
                additionalProperties: true,
            ),
        ),
        responses: [
            new OA\Response(response: 201, description: 'The deal was saved, the body is empty.'),
            new OA\Response(
                response: 400,
                description: 'The body is empty, not valid JSON, or an empty JSON object or array.',
            ),
            new OA\Response(
                response: 422,
                description: 'TIE code or slug is missing, no such deal exists or it belongs to another event.',
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
        ],
        security: [new OA\Security\Requirement('dealKey')],
    )]
    public function catchDataFromGoogleForm(
        Request $request,
        Response $response,
        Event $authorizedEvent,
    ): Response {
        $jsonFromBody = $this->getParsedJsonFromBody($request);

        if ($jsonFromBody === []) {
            $this->sentryCollector->collect(new \Exception('No data in request body'));

            return $response->withStatus(400);
        }

        $deal = $this->dealRepository->trySaveNewDealFromGoogleForm(
            $jsonFromBody,
            $authorizedEvent,
            $this->sentryCollector,
        );
        if ($deal === null) {
            $this->sentryCollector->collect(new \Exception(sprintf(
                'Missing data or invalid auth in request. Body: %s',
                serialize($jsonFromBody),
            )));

            return $response->withStatus(422);
        }

        return $response->withStatus(201);
    }

    #[AllowIstAdmin]
    #[AllowContingentAdmins]
    public function setDealAsDone(
        Request $request,
        Response $response,
        Event $event,
        int $participantId,
        string $dealSlug,
    ): Response {
        $participant = $this->participantRepository->getParticipantById($participantId, $event);
        $this->dealRepository->setDealAsDone($participant, $dealSlug);

        return $this->redirect(
            $request,
            $response,
            'admin-mend-participant',
            [
                'participantId' => (string)$participantId,
            ],
        );
    }
}
