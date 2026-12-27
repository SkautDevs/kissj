<?php

declare(strict_types=1);

namespace kissj\Programme\DTO;

use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ProgrammeApiPaymentDTO
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(
            description: 'Amount to pay in whole units of the currency.',
            minimum: 0,
        ))]
        public int $price,
        #[OA\Property(schema: new OA\Schema(
            description: 'Currency as the organizers write it, for display. It need not be an ISO code.',
        ))]
        public string $currency,
        #[OA\Property(schema: new OA\Schema(
            description: 'When the order has to be paid by, as an ISO 8601 (Atom) timestamp.',
            format: 'date-time',
        ))]
        public string $due,
        #[OA\Property(schema: new OA\Schema(description: 'Account number to pay to, in the local form.'))]
        public string $accountNumber,
        #[OA\Property(schema: new OA\Schema(description: 'IBAN of the same account, may contain spaces.'))]
        public string $iban,
        #[OA\Property(schema: new OA\Schema(description: 'SWIFT code of the bank, may be empty.'))]
        public string $swift,
        #[OA\Property(schema: new OA\Schema(
            description: 'Variable symbol, the payment is recognized by it.',
        ))]
        public string $variableSymbol,
        #[OA\Property(schema: new OA\Schema(description: 'Constant symbol, may be empty.'))]
        public string $constantSymbol,
        #[OA\Property(schema: new OA\Schema(description: 'Message for the recipient of the payment.'))]
        public string $note,
        #[OA\Property(schema: new OA\Schema(
            description: 'Content of the QR code with the payment, in the Czech SPD format.',
        ))]
        public string $qrPayment,
    ) {
    }
}
