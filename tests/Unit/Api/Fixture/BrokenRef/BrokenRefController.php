<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Fixture\BrokenRef;

use OpenApi\Spec as OA;

class BrokenRefController
{
    #[OA\Operation\Get(
        path: '/broken',
        operationId: 'broken',
        responses: [
            new OA\Response(response: 200, description: 'Broken', content: new OA\Schema(ref: NotASchema::class)),
        ],
    )]
    public function broken(): void
    {
    }
}
