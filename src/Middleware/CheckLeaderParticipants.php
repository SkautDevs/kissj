<?php

declare(strict_types=1);

namespace kissj\Middleware;

use kissj\Authorization\AccessRefusal;
use kissj\Authorization\RefusalException;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\Patrol\PatrolLeader;
use kissj\Participant\Patrol\PatrolService;
use kissj\Participant\TechnicalTeam\TechnicalTeamLeader;
use kissj\Participant\TechnicalTeam\TechnicalTeamService;
use kissj\Participant\Troop\TroopLeader;
use kissj\Participant\Troop\TroopParticipantRepository;
use kissj\Participant\Troop\TroopService;
use LogicException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as ResponseHandler;
use Slim\Routing\RouteContext;

/**
 * participants actions are allowed only for their Patrol Leader or for their Troop Leader
 */
class CheckLeaderParticipants extends BaseMiddleware
{
    public function __construct(
        private readonly PatrolService $patrolService,
        private readonly TroopService $troopService,
        private readonly TroopParticipantRepository $troopParticipantRepository,
        private readonly TechnicalTeamService $technicalTeamService,
        private readonly ParticipantRepository $participantRepository,
    ) {
    }

    public function process(Request $request, ResponseHandler $handler): Response
    {
        $route = RouteContext::fromRequest($request)->getRoute();
        if ($route === null) {
            throw new LogicException('Cannot access route in CheckLeaderParticipants middleware');
        }

        $participantId = (int)$route->getArgument('participantId');
        $leader = $this->participantRepository->getParticipantFromUser($this->getUser($request));

        if ($leader instanceof PatrolLeader) {
            if (!$this->patrolService->patrolParticipantBelongsPatrolLeader(
                $this->patrolService->getPatrolParticipant($participantId),
                $leader,
            )) {
                throw new RefusalException(AccessRefusal::WrongPatrol);
            }
        } elseif ($leader instanceof TroopLeader) {
            if (!$this->troopService->troopParticipantBelongsTroopLeader(
                $this->troopParticipantRepository->get($participantId),
                $leader,
            )) {
                throw new RefusalException(AccessRefusal::WrongTroop);
            }
        } elseif ($leader instanceof TechnicalTeamLeader) {
            $technicalTeamParticipant = $this->technicalTeamService->findTechnicalTeamParticipant($participantId);
            if (
                $technicalTeamParticipant === null
                || $this->technicalTeamService->belongsToLeader($technicalTeamParticipant, $leader) === false
            ) {
                throw new RefusalException(AccessRefusal::WrongTechnicalTeam);
            }
        } else {
            throw new RefusalException(AccessRefusal::NotLeader);
        }

        return $handler->handle($request);
    }
}
