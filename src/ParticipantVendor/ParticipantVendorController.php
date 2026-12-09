<?php

declare(strict_types=1);

namespace kissj\ParticipantVendor;

use kissj\AbstractController;
use kissj\ApiClient\AcceptsApiClients;
use kissj\ApiClient\ApiClient;
use kissj\ApiClient\ApiClientType;
use kissj\Event\Event;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\Troop\TroopParticipant;
use OpenApi\Spec as OA;
use Psr\Http\Message\ResponseInterface as Response;

class ParticipantVendorController extends AbstractController
{
    public function __construct(
        private readonly ParticipantRepository $participantRepository,
    ) {
    }

    #[OA\Operation\Post(
        path: '/v3/vendor/bearercheck',
        operationId: 'vendor-bearer-check',
        summary: 'Checks that the key of a security or medical scanner is valid.',
        tags: ['vendor'],
        responses: [
            new OA\Response(response: 200, description: 'The key belongs to an event, the body is empty.'),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
        ],
        security: [new OA\Security\Requirement('securityKey'), new OA\Security\Requirement('medicalKey')],
    )]
    #[AcceptsApiClients(ApiClientType::Security, ApiClientType::Medical)]
    public function bearerCheck(Response $response): Response
    {
        return $response->withStatus(200);
    }

    #[OA\Operation\Get(
        path: '/v3/vendor/participant/{tieCode}',
        operationId: 'vendor-participant-by-tie-code',
        summary: 'Gets the data of a participant of the event for a vendor, found by TIE code.',
        description: 'Only the key of the medical scanner adds the health fields to the participant.',
        tags: ['vendor'],
        parameters: [
            new OA\Parameter\Path(
                name: 'tieCode',
                description: 'TIE code of a participant of the event.',
                schema: new OA\Schema(type: 'string'),
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The participant of the event.',
                content: new OA\Schema(ref: VendoredParticipantResponseDTO::class),
            ),
            new OA\Response(response: 404, description: 'No participant of the event has this TIE code.'),
            new OA\Response(response: 500, description: 'The participant data could not be encoded to JSON.'),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
        ],
        security: [new OA\Security\Requirement('securityKey'), new OA\Security\Requirement('medicalKey')],
    )]
    #[AcceptsApiClients(ApiClientType::Security, ApiClientType::Medical)]
    public function retrieveParticipantByTieCode(
        Response $response,
        Event $authorizedEvent,
        ApiClient $apiClient,
        string $tieCode,
    ): Response {
        $participant = $this->participantRepository->findOneByTieCodeAndEvent($tieCode, $authorizedEvent);

        if ($participant === null) {
            return $response->withStatus(404);
        }

        $vendoredParticipant = new VendoredParticipantType(
            $participant->role->value ?? 'norole',
            $participant->firstName,
            $participant->lastName,
            $participant->birthDate?->format('Y-m-d'),
            $participant->nickname,
        );


        if ($participant instanceof TroopParticipant && $participant->troopLeader !== null) {
            $vendoredParticipant->leaderName = $participant->troopLeader->getFullName();
            $vendoredParticipant->leaderContact = $participant->troopLeader->telephoneNumber;
        }
        if ($apiClient->clientType === ApiClientType::Medical) {
            $vendoredParticipant->physicalHealth = $participant->healthProblems;
            $vendoredParticipant->psychicalHealth = $participant->psychicalHealthProblems;
            $vendoredParticipant->medicaments = $participant->medicaments;
        }

        $body = json_encode($vendoredParticipant);

        if ($body === false) {
            return $response->withStatus(500);
        }

        return $this->getResponseWithJson($response, new VendoredParticipantResponseDTO($body));
    }
}
