<?php

declare(strict_types=1);

namespace kissj\Middleware;

use kissj\Authorization\AccessRefusal;
use kissj\Authorization\RefusalException;
use kissj\Participant\ParticipantRepository;
use LogicException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as ResponseHandler;
use Slim\Routing\RouteContext;

class ParticipantOwnerOrAdminMiddleware extends BaseMiddleware
{
    public function __construct(
        private readonly ParticipantRepository $participantRepository,
    ) {
    }

    public function process(Request $request, ResponseHandler $handler): Response
    {
        $route = RouteContext::fromRequest($request)->getRoute();
        $filename = $route?->getArgument('filename');
        if ($filename === null) {
            throw new LogicException('Missing filename route argument');
        }

        $user = $this->getUser($request);
        $participant = $this->participantRepository->findParticipantByUploadedFilename($filename, $user->event);
        if ($participant === null) {
            throw new RefusalException(AccessRefusal::FileNotFound);
        }

        $isOwner = $participant->getUserButNotNull()->id === $user->id;
        $isAllowedAdmin = $user->isAdmin()
            && $this->participantRepository->isParticipantVisibleToAdmin($participant->id, $user);
        if ($isOwner || $isAllowedAdmin) {
            $request = $request->withAttribute('participant', $participant);

            return $handler->handle($request);
        }

        throw new RefusalException(AccessRefusal::FileNotFound);
    }
}
