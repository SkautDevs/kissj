<?php

declare(strict_types=1);

namespace kissj\Payment;

enum PaymentKind: string
{
    case Registration = 'registration';
    case Order = 'order';
}
