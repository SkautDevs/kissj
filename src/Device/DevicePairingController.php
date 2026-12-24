<?php

declare(strict_types=1);

namespace kissj\Device;

use kissj\AbstractController;
use kissj\Device\DTO\AppLoginQrDTO;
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

    public function disconnect(Request $request, Response $response, User $user): Response
    {
        $this->devicePairingService->disconnectAllDevices(
            $this->participantRepository->getParticipantFromUser($user),
        );

        $this->flashMessages->success('flash.success.devicesDisconnected');

        return $this->redirect($request, $response, 'dashboard');
    }

    public function showLogin(Request $request, Response $response): Response
    {
        return $this->redirect($request, $response, 'dashboard');
    }

    /**
     * Answers with the QR itself, as a page or as JSON: neither puts the token into an address of kissj, which
     * a redirect to a page of our own would have to do. The JSON holds the drawing only, never the address as text.
     */
    public function createLogin(Request $request, Response $response, Event $event, User $user): Response
    {
        $loginUrl = $this->mintLoginUrl($request, $event, $user);
        $response = $response->withHeader('Cache-Control', 'no-store');

        if (str_contains($request->getHeaderLine('Accept'), 'application/json')) {
            return $this->getResponseWithJson($response, new AppLoginQrDTO(
                $this->qrCodeService->generateQrSvgFromString($loginUrl),
                DeviceLoginToken::lifetimeInSeconds(),
            ));
        }

        return $this->view->render(
            $response->withHeader(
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

    /** Puts the token only into the redirect to the app, which is where it is going */
    public function open(Request $request, Response $response, Event $event, User $user): Response
    {
        return $response
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Location', $this->mintLoginUrl($request, $event, $user))
            ->withStatus(303);
    }

    private function mintLoginUrl(Request $request, Event $event, User $user): string
    {
        if ($this->devicePairingService->eventAppUrl($event) === null) {
            throw new HttpNotFoundException($request);
        }

        $participant = $this->participantRepository->getParticipantFromUser($user);

        return $this->deviceLoginService->loginUrl(
            $event,
            $participant,
            $this->deviceLoginService->create($participant),
        ) ?? throw new LogicException('Event with an app address has no login address');
    }
}
