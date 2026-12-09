<?php

declare(strict_types=1);

namespace kissj\Participant;

use kissj\AbstractController;
use kissj\ApiClient\AcceptsApiClients;
use kissj\ApiClient\ApiClientType;
use kissj\Event\Event;
use kissj\Participant\DTO\ParticipantApiRoleDTO;
use kissj\Participant\DTO\ParticipantApiRolesDTO;
use kissj\Participant\DTO\ParticipantApiSubcampDTO;
use kissj\Participant\DTO\ParticipantApiSubcampsDTO;
use OpenApi\Spec as OA;
use Psr\Http\Message\ResponseInterface as Response;

class ParticipantApiController extends AbstractController
{
    public function __construct(
        private readonly ParticipantRepository $participantRepository,
    ) {
    }

    #[OA\Operation\Get(
        path: '/v3/participant/roles',
        operationId: 'participant-api-roles',
        summary: 'Lists the identifiers of the participants with their own login who are not cancelled, by role.',
        description: 'Only participants whose user is open, closed, approved or paid are listed. Patrol'
            . ' participants and technical team participants have no own login and are left out. A role without'
            . ' participants is left out.',
        tags: ['event'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Roles that have participants, each with the identifiers of its participants.',
                content: new OA\Schema(ref: ParticipantApiRolesDTO::class),
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
        ],
        security: [new OA\Security\Requirement('eventKey')],
    )]
    #[AcceptsApiClients(ApiClientType::Event)]
    public function roles(Response $response, Event $authorizedEvent): Response
    {
        $idsByRole = $this->participantRepository->findParticipantIdsByRole($authorizedEvent);

        $roles = [];
        foreach (ParticipantRole::all() as $role) {
            if (isset($idsByRole[$role->value])) {
                $roles[] = new ParticipantApiRoleDTO($role->value, $idsByRole[$role->value]);
            }
        }

        return $this->getResponseWithJson($response, new ParticipantApiRolesDTO($roles));
    }

    #[OA\Operation\Get(
        path: '/v3/participant/subcamps',
        operationId: 'participant-api-subcamps',
        summary: 'Lists the identifiers of the participants with their own login who are not cancelled, by subcamp.',
        description: 'Only participants whose user is open, closed, approved or paid are listed. Only patrol'
            . ' leaders, troop leaders and troop participants have a subcamp, a troop participant has the subcamp of'
            . ' its leader. Participants without a subcamp, subcamps the event does not offer and subcamps without'
            . ' participants are left out.',
        tags: ['event'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Subcamps that have participants, each with the identifiers of its participants.',
                content: new OA\Schema(ref: ParticipantApiSubcampsDTO::class),
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
        ],
        security: [new OA\Security\Requirement('eventKey')],
    )]
    #[AcceptsApiClients(ApiClientType::Event)]
    public function subcamps(Response $response, Event $authorizedEvent): Response
    {
        $idsBySubcamp = $this->participantRepository->findParticipantIdsBySubcamp($authorizedEvent);

        $subcamps = array_map(
            static fn (string $code): ParticipantApiSubcampDTO => new ParticipantApiSubcampDTO(
                $code,
                $idsBySubcamp[$code],
            ),
            array_values(array_filter(
                array_keys($authorizedEvent->eventType->getSubcampOptions()),
                static fn (string $code): bool => isset($idsBySubcamp[$code]),
            )),
        );

        return $this->getResponseWithJson($response, new ParticipantApiSubcampsDTO($subcamps));
    }
}
