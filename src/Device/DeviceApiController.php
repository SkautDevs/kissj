<?php

declare(strict_types=1);

namespace kissj\Device;

use kissj\AbstractController;
use kissj\ApiClient\AcceptsApiClients;
use kissj\ApiClient\ApiClientType;
use kissj\Application\DateTimeUtils;
use kissj\Device\DTO\DeviceApiOkDTO;
use kissj\Device\DTO\DeviceApiPairingApprovedDTO;
use kissj\Device\DTO\DeviceApiPairingStartDTO;
use kissj\Device\DTO\DeviceApiPairingStatusDTO;
use kissj\Event\Event;
use LogicException;
use OpenApi\Spec as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class DeviceApiController extends AbstractController
{
    public function __construct(
        private readonly DevicePairingService $devicePairingService,
    ) {
    }

    #[OA\Operation\Post(
        path: '/v3/device/pairing/start',
        operationId: 'device-api-pairing-start',
        summary: 'Starts pairing a device with a participant and returns the codes to show and to poll with.',
        description: 'A new start for the same device replaces its pending pairing, whose device code then polls'
            . ' expired.',
        tags: ['event'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\Schema(
                properties: [
                    new OA\Property(property: 'deviceId', schema: new OA\Schema(
                        description: 'Identifier of the device, for example a hash of the session of the app.',
                        type: 'string',
                        pattern: '^[0-9a-f]{64}$',
                    )),
                ],
                required: ['deviceId'],
            ),
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'The pairing is started.',
                content: new OA\Schema(ref: DeviceApiPairingStartDTO::class),
            ),
            new OA\Response(
                response: 400,
                description: 'The deviceId is missing or is not 64 lowercase hexadecimal characters.',
                content: new OA\MediaType(
                    mediaType: 'text/plain',
                    schema: new OA\Schema(type: 'string'),
                    example: 'Invalid deviceId',
                ),
            ),
            new OA\Response(
                response: 429,
                description: 'The event has too many pending pairings, try again later.',
                content: new OA\MediaType(
                    mediaType: 'text/plain',
                    schema: new OA\Schema(type: 'string'),
                    example: 'Too many pending pairings',
                ),
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
        ],
        security: [new OA\Security\Requirement('eventKey')],
    )]
    #[AcceptsApiClients(ApiClientType::Event)]
    public function pairingStart(Request $request, Response $response, Event $authorizedEvent): Response
    {
        $deviceId = $this->getParsedJsonFromBody($request)['deviceId'] ?? null;
        if (is_string($deviceId) === false || preg_match('/^[0-9a-f]{64}$/D', $deviceId) !== 1) {
            $response->getBody()->write('Invalid deviceId');

            return $response->withStatus(400)->withHeader('Content-Type', 'text/plain');
        }

        $pairing = $this->devicePairingService->start($authorizedEvent, $deviceId);
        if ($pairing === null) {
            $response->getBody()->write('Too many pending pairings');

            return $response->withStatus(429)->withHeader('Content-Type', 'text/plain');
        }

        $verificationUrl = $this->getRouter($request)->fullUrlFor(
            $request->getUri(),
            'dashboard',
            ['eventSlug' => $authorizedEvent->slug],
        ) . '#devicePairing';

        return $this->getResponseWithJson($response, new DeviceApiPairingStartDTO(
            $pairing->deviceCode,
            $pairing->userCode,
            $verificationUrl,
            DateTimeUtils::formatAtom($pairing->expiresAt),
            DevicePairing::POLL_INTERVAL_SECONDS,
        ));
    }

    #[OA\Operation\Post(
        path: '/v3/device/pairing/poll',
        operationId: 'device-api-pairing-poll',
        summary: 'Reports the state of a pairing, with the device session token once a participant approved it.',
        tags: ['event'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\Schema(
                properties: [
                    new OA\Property(property: 'deviceCode', schema: new OA\Schema(
                        description: 'Device code from the start of the pairing. A missing or unknown code polls'
                            . ' expired.',
                        type: 'string',
                    )),
                ],
                required: ['deviceCode'],
            ),
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'The state of the pairing; an approved pairing carries the device session token.',
                content: new OA\Schema(type: 'object', oneOf: [
                    new OA\Schema(ref: DeviceApiPairingStatusDTO::class),
                    new OA\Schema(ref: DeviceApiPairingApprovedDTO::class),
                ]),
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
        ],
        security: [new OA\Security\Requirement('eventKey')],
    )]
    #[AcceptsApiClients(ApiClientType::Event)]
    public function pairingPoll(Request $request, Response $response, Event $authorizedEvent): Response
    {
        $deviceCode = $this->getParsedJsonFromBody($request)['deviceCode'] ?? null;
        $result = $this->devicePairingService->poll(is_string($deviceCode) ? $deviceCode : '', $authorizedEvent);

        if ($result->status !== DevicePairingPollStatus::Approved) {
            return $this->getResponseWithJson($response, new DeviceApiPairingStatusDTO($result->status->value));
        }

        return $this->getResponseWithJson($response, new DeviceApiPairingApprovedDTO(
            $result->status->value,
            $result->sessionToken ?? throw new LogicException('Approved poll result has no session token'),
            DateTimeUtils::formatAtom(
                $result->sessionExpiresAt ?? throw new LogicException('Approved poll result has no expiry'),
            ),
        ));
    }

    #[OA\Operation\Post(
        path: '/v3/device/session/revoke',
        operationId: 'device-api-session-revoke',
        summary: 'Ends the device session that the request carries.',
        tags: ['event'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The session is ended, its token answers 401 from now on.',
                content: new OA\Schema(ref: DeviceApiOkDTO::class),
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
        ],
        security: [new OA\Security\Requirement(schemes: ['eventKey' => [], 'deviceSession' => []])],
    )]
    #[AcceptsApiClients(ApiClientType::Event)]
    public function revokeSession(Request $request, Response $response): Response
    {
        $session = $request->getAttribute('deviceSession');
        if ($session instanceof DeviceSession === false) {
            throw new LogicException('Session revoke runs without device session');
        }

        $this->devicePairingService->revokeSession($session);

        return $this->getResponseWithJson($response, new DeviceApiOkDTO(true));
    }
}
