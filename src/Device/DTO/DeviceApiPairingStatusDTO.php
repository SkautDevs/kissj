<?php

declare(strict_types=1);

namespace kissj\Device\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class DeviceApiPairingStatusDTO
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(
            description: 'pending: not approved yet. slowDown: polled sooner than the interval, poll again later.'
                . ' expired: the code is expired, used, unknown or replaced, start a new pairing.',
            enum: ['pending', 'slowDown', 'expired'],
        ))]
        public string $status,
    ) {
    }
}
