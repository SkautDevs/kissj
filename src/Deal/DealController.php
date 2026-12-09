<?php

declare(strict_types=1);

namespace kissj\Deal;

use kissj\AbstractController;
use kissj\Authorization\AllowContingentAdmins;
use kissj\Authorization\AllowIstAdmin;
use kissj\Participant\ParticipantRepository;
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
