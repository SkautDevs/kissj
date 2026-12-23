<?php

declare(strict_types=1);

namespace Tests\Unit\Api\Fixture\LongDescription;

use OpenApi\Spec as OA;

#[OA\Info(title: 'Long descriptions', version: '1.0.0')]
class LongDescriptionController
{
    public const string LONG = 'The participant\'s text with a colon: it is long enough to need more than one line'
        . ' of the contract, # is not a comment in it, and it comes back from the parser exactly as it was written'
        . ' in the attribute.';
    public const string DOUBLE_SPACE = 'A text with a double  space cannot be folded without a change of its value,'
        . ' so it stays on one line even though it is too long for it.';

    #[OA\Operation\Get(
        path: '/long',
        operationId: 'long',
        responses: [
            new OA\Response(response: 200, description: self::LONG),
            new OA\Response(response: 403, description: self::DOUBLE_SPACE),
            new OA\Response(response: 404, description: 'Short: one line.'),
        ],
    )]
    public function long(): void
    {
    }
}
