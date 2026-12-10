<?php

declare(strict_types=1);

namespace kissj\Programme;

use kissj\AbstractController;
use kissj\Event\Event;
use kissj\Participant\ParticipantRepository;
use Psr\Http\Message\ResponseInterface as Response;
use stdClass;

class ProgrammeJsonController extends AbstractController
{
    public function __construct(
        private readonly ProgrammeEnrolmentService $programmeEnrolmentService,
        private readonly ProgrammeRepository $programmeRepository,
        private readonly ParticipantRepository $participantRepository,
    ) {
    }

    public function assign(Response $response, Event $event, int $programmeId, int $participantId): Response
    {
        $programme = $this->programmeRepository->getActiveById($programmeId, $event);
        $participant = $this->participantRepository->findParticipantById($participantId, $event);
        if ($participant === null) {
            return $this->conflictJsonResponse(
                $response,
                'participantNotFound',
                'flash.warning.programmeParticipantNotFound',
            );
        }

        return $this->resultJsonResponse(
            $response,
            $this->programmeEnrolmentService->adminAssign($programme, $participant),
        );
    }

    public function remove(Response $response, Event $event, int $programmeId, int $participantId): Response
    {
        $programme = $this->programmeRepository->getActiveById($programmeId, $event);
        $participant = $this->participantRepository->findParticipantById($participantId, $event);
        if ($participant === null) {
            return $this->conflictJsonResponse(
                $response,
                'participantNotFound',
                'flash.warning.programmeParticipantNotFound',
            );
        }

        return $this->resultJsonResponse(
            $response,
            $this->programmeEnrolmentService->adminRemove($programme, $participant),
        );
    }

    private function resultJsonResponse(Response $response, ProgrammeEnrolmentResult $result): Response
    {
        if ($result->error !== null) {
            return $this->conflictJsonResponse($response, $result->error->value, $result->flashKey());
        }

        return $this->getResponseWithJson($response, new stdClass());
    }
}
