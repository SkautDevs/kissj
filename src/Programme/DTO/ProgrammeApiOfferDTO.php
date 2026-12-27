<?php

declare(strict_types=1);

namespace kissj\Programme\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ProgrammeApiOfferDTO
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(description: 'Identifier of the programme.'))]
        public int $programmeId,
        #[OA\Property(schema: new OA\Schema(
            description: 'Whole price in whole units of the currency: payerPrice + memberPrice * memberCount. Send it'
                . ' back as confirmedPrice.',
            minimum: 1,
        ))]
        public int $price,
        #[OA\Property(schema: new OA\Schema(
            description: 'Currency as the organizers write it, for display. It need not be an ISO code.',
        ))]
        public string $currency,
        #[OA\Property(schema: new OA\Schema(
            description: 'Part of the price for the one who pays, 0 when they pay only for members.',
            minimum: 0,
        ))]
        public int $payerPrice,
        #[OA\Property(schema: new OA\Schema(
            description: 'Price for one member of the patrol or the technical team, 0 when members add nothing.',
            minimum: 0,
        ))]
        public int $memberPrice,
        #[OA\Property(schema: new OA\Schema(
            description: 'Number of members in the price: all members for a leader, 1 for a member who enrols alone'
                . ' and whose leader pays, 0 for anyone else.',
            minimum: 0,
        ))]
        public int $memberCount,
        #[OA\Property(schema: new OA\Schema(
            description: 'When an order made now would have to be paid by, as an ISO 8601 (Atom) timestamp.',
            format: 'date-time',
        ))]
        public string $due,
    ) {
    }
}
