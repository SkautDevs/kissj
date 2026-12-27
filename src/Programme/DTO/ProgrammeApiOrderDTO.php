<?php

declare(strict_types=1);

namespace kissj\Programme\DTO;

use kissj\Order\OrderStatus;
use OpenApi\Spec as OA;

#[OA\Schema]
readonly class ProgrammeApiOrderDTO
{
    public function __construct(
        #[OA\Property(schema: new OA\Schema(description: 'Identifier of the programme.'))]
        public int $programmeId,
        #[OA\Property(schema: new OA\Schema(
            description: 'waiting: the place is held until the order is paid or expires. paid: the order is paid and'
                . ' the participant cannot leave the programme. waived: the participant is enrolled and pays nothing.'
                . ' expired: the payment did not come and the place was released.',
            enum: [
                OrderStatus::Waiting->value,
                OrderStatus::Paid->value,
                OrderStatus::Waived->value,
                OrderStatus::Expired->value,
            ],
        ))]
        public string $status,
        #[OA\Property(
            schema: new OA\Schema(description: 'How to pay the order, null unless it is waiting.'),
            required: true,
        )]
        public ?ProgrammeApiPaymentDTO $payment,
    ) {
    }
}
