<?php

declare(strict_types=1);

namespace kissj\Participant;

use kissj\AbstractController;
use kissj\Event\Event;
use kissj\Participant\DTO\ParticipantApiRoleDTO;
use kissj\Participant\DTO\ParticipantApiRolesDTO;
use kissj\Participant\DTO\ParticipantApiSubcampDTO;
use kissj\Participant\DTO\ParticipantApiSubcampsDTO;
use Psr\Http\Message\ResponseInterface as Response;

class ParticipantApiController extends AbstractController
{
    public function __construct(
        private readonly ParticipantRepository $participantRepository,
    ) {
    }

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
