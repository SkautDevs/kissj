<?php

declare(strict_types=1);

namespace kissj\Device\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class DeviceApiPairingStartDTO
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(
            description: 'Secret code to poll the pairing with, never shown to anyone.',
            pattern: '^[0-9a-f]{32}$',
        ))]
        public string $deviceCode,
        #[OA\Property(schema: new OA\Schema(
            description: 'Code the participant enters on the kissj dashboard, six digits without a separator.',
            pattern: '^[0-9]{6}$',
        ))]
        public string $userCode,
        #[OA\Property(schema: new OA\Schema(
            description: 'Absolute URL of the pairing card on the kissj dashboard of the event, with the user code in'
                . ' its query parameter code. The card asks the participant to confirm that code.',
            format: 'uri',
        ))]
        public string $verificationUrl,
        #[OA\Property(schema: new OA\Schema(
            description: 'Time both codes expire as an ISO 8601 (Atom) timestamp, one hour after the start.',
            format: 'date-time',
        ))]
        public string $expiresAt,
        #[OA\Property(schema: new OA\Schema(description: 'Seconds to wait between two polls.'))]
        public int $interval,
    ) {
    }
}
