<?php

declare(strict_types=1);

namespace kissj\ParticipantVendor;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class VendoredParticipantResponseDTO
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(
            description: 'The participant encoded as JSON text.',
            contentMediaType: 'application/json',
            contentSchema: new OA\Schema(ref: VendoredParticipantType::class),
        ))]
        public string $participant,
    ) {
    }
}
