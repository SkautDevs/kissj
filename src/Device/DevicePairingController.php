<?php

declare(strict_types=1);

namespace kissj\Device;

use kissj\AbstractController;
use kissj\Event\Event;
use kissj\Middleware\ContentSecurityPolicy;
use kissj\Participant\ParticipantRepository;
use kissj\Payment\QrCodeService;
use kissj\User\User;
use LogicException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;

class DevicePairingController extends AbstractController
{
    public function __construct(
        private readonly DevicePairingService $devicePairingService,
        private readonly DeviceLoginService $deviceLoginService,
        private readonly ParticipantRepository $participantRepository,
        private readonly QrCodeService $qrCodeService,
        private readonly ContentSecurityPolicy $contentSecurityPolicy,
    ) {
    }

    public function pair(Request $request, Response $response, Event $event, User $user): Response
    {
        $this->devicePairingService->approveEnteredCode(
            $this->getParameterFromBody($request, 'code'),
            $event,
            $this->participantRepository->getParticipantFromUser($user),
        );

        $this->flashMessages->success('flash.success.devicePaired');

        return $this->redirect($request, $response, 'dashboard');
    }

    public function showLogin(Request $request, Response $response): Response
    {
        return $this->redirect($request, $response, 'dashboard');
    }

    /** Answers with the page itself: a redirect would have to carry the token in a URL or in the session */
    public function createLogin(Request $request, Response $response, Event $event, User $user): Response
    {
        if ($this->devicePairingService->eventAppUrl($event) === null) {
            throw new HttpNotFoundException($request);
        }

        $loginToken = $this->deviceLoginService->create($this->participantRepository->getParticipantFromUser($user));
        $loginUrl = $this->deviceLoginService->loginUrl($event, $loginToken)
            ?? throw new LogicException('Event with an app address has no login address');

        return $this->view->render(
            $response
                ->withHeader('Cache-Control', 'no-store')
                ->withHeader(
                    'Content-Security-Policy',
                    $this->contentSecurityPolicy->getHeaderValueWithDataImages($request),
                ),
            'participant/appLogin.twig',
            [
                'loginUrl' => $loginUrl,
                'loginQrCode' => $this->qrCodeService->generateQrBase64FromString($loginUrl),
            ],
        );
    }
}
