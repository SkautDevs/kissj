<?php

declare(strict_types=1);

namespace kissj\Api;

use kissj\Middleware\DeviceSessionMiddleware;
use OpenApi\Spec as OA;

#[OA\Info(
    title: 'KISSJ API',
    description: 'Texts for a person, such as names and the message of a refusal, come in the language of the'
        . ' request: the best match of its Accept-Language header among the languages of the event its API key'
        . ' belongs to, and the first language of the event when nothing matches or the header is missing.'
        . ' A request without an API key gets Czech.',
    version: '4.0.0',
)]
#[OA\Tag(name: 'event', description: 'Used by eventApp, the self-service app of event participants.')]
#[OA\Tag(name: 'entry', description: 'Used by the entry app at the event gate.')]
#[OA\Tag(name: 'vendor', description: 'Used by the security and medical scanners.')]
#[OA\Tag(name: 'public', description: 'Open to anyone, no key needed.')]
#[OA\Tag(
    name: 'deal',
    description: 'Used by a training or a form that reports a finished deal. The token of the deal is the only'
        . ' credential.',
)]
#[OA\Security\Scheme\Http(description: 'API key of eventApp.', scheme: 'bearer', component: 'eventKey')]
#[OA\Security\Scheme\Http(description: 'API key of the entry app.', scheme: 'bearer', component: 'entryKey')]
#[OA\Security\Scheme\Http(
    description: 'API key of the security scanner.',
    scheme: 'bearer',
    component: 'securityKey',
)]
#[OA\Security\Scheme\Http(
    description: 'API key of the medical scanner. Opens health data.',
    scheme: 'bearer',
    component: 'medicalKey',
)]
#[OA\Security\Scheme\ApiKey(
    description: 'Device session token of one participant, sent together with eventKey. eventApp gets it by'
        . ' pairing a device: device-api-pairing-poll returns it once the participant approves the pairing,'
        . ' or by trading a one-time login token: device-api-login-exchange returns it for the token from the'
        . ' address KISSJ shows the participant.'
        . ' It stays valid for six months after its last use, until it is revoked, the participant is cancelled'
        . ' or the event has no current eventApp client.',
    name: DeviceSessionMiddleware::HEADER,
    in: OA\SchemeIn::Header,
    component: 'deviceSession',
)]
#[OA\Response(
    description: 'The API key or the device session is missing or wrong. The body is empty or a plain text reason'
        . ' whatever the Content-Type says.',
    component: 'Unauthorized',
)]
class ApiContract
{
}
