<?php

declare(strict_types=1);

namespace kissj\Api;

use kissj\Middleware\DeviceSessionMiddleware;
use OpenApi\Spec as OA;

#[OA\Info(title: 'KISSJ API', version: '1.0.0')]
#[OA\Tag(name: 'event', description: 'Used by eventApp, the self-service app of event participants.')]
#[OA\Tag(name: 'entry', description: 'Used by the entry app at the event gate.')]
#[OA\Tag(name: 'vendor', description: 'Used by vendor terminals.')]
#[OA\Tag(name: 'deal', description: 'Used by the deal Google Form.')]
#[OA\Tag(name: 'public', description: 'Open to anyone, no key needed.')]
#[OA\Security\Scheme\Http(description: 'API key of eventApp.', scheme: 'bearer', component: 'eventKey')]
#[OA\Security\Scheme\Http(description: 'API key of the entry app.', scheme: 'bearer', component: 'entryKey')]
#[OA\Security\Scheme\Http(description: 'API key of vendor terminals.', scheme: 'bearer', component: 'vendorKey')]
#[OA\Security\Scheme\Http(description: 'API key of the deal Google Form.', scheme: 'bearer', component: 'dealKey')]
#[OA\Security\Scheme\ApiKey(
    description: 'Device session token of one participant, sent together with eventKey. eventApp gets it by'
        . ' pairing a device: device-api-pairing-poll returns it once the participant approves the pairing.'
        . ' It stays valid for six months after its last use, until it is revoked, the participant is cancelled'
        . ' or the event has no eventKey any more.',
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
