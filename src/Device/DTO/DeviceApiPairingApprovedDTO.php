<?php

declare(strict_types=1);

namespace kissj\Device\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class DeviceApiPairingApprovedDTO
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(description: 'The participant approved the pairing.', enum: ['approved']))]
        public string $status,
        #[OA\Property(schema: new OA\Schema(
            description: 'Device session token, sent as the deviceSession credential. Stop polling after this'
                . ' answer: a repeat poll within a minute returns a new token and the earlier one stops working.',
            pattern: '^[0-9a-f]{64}$',
        ))]
        public string $sessionToken,
        #[OA\Property(schema: new OA\Schema(
            description: 'Time the device session expires as an ISO 8601 (Atom) timestamp.',
            format: 'date-time',
        ))]
        public string $expiresAt,
    ) {
    }
}
