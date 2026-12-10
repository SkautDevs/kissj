<?php

declare(strict_types=1);

namespace kissj\Middleware;

use kissj\Authorization\AccessRefusal;
use kissj\Authorization\RefusalException;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantRole;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as ResponseHandler;

abstract class AbstractRoleOnlyMiddleware extends BaseMiddleware
{
    public function __construct(
        private readonly ParticipantRepository $participantRepository,
    ) {
    }

    abstract protected function getRole(): ParticipantRole;

    abstract protected function getRefusalReason(): AccessRefusal;

    public function process(Request $request, ResponseHandler $handler): Response
    {
        $participant = $this->participantRepository->getParticipantFromUser($this->getUser($request));
        if ($participant->role !== $this->getRole()) {
            throw new RefusalException($this->getRefusalReason());
        }

        return $handler->handle($request);
    }
}
