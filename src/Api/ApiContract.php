<?php

declare(strict_types=1);

namespace kissj\Api;

use OpenApi\Spec as OA;

#[OA\Info(title: 'KISSJ API', version: '1.0.0')]
#[OA\Tag(name: 'event', description: 'Used by eventApp, the self-service app of event participants.')]
#[OA\Tag(name: 'entry', description: 'Used by the entry app at the event gate.')]
#[OA\Tag(name: 'vendor', description: 'Used by vendor terminals.')]
#[OA\Tag(name: 'deal', description: 'Used by the deal Google form.')]
#[OA\Tag(name: 'public', description: 'Open to anyone, no key needed.')]
#[OA\Security\Scheme\Http(description: 'API key of eventApp.', scheme: 'bearer', component: 'eventKey')]
#[OA\Security\Scheme\Http(description: 'API key of the entry app.', scheme: 'bearer', component: 'entryKey')]
#[OA\Security\Scheme\Http(description: 'API key of vendor terminals.', scheme: 'bearer', component: 'vendorKey')]
#[OA\Security\Scheme\Http(description: 'API key of the deal Google form.', scheme: 'bearer', component: 'dealKey')]
#[OA\Response(description: 'The API key is missing or wrong, the body is a plain text.', component: 'Unauthorized')]
class ApiContract
{
}
