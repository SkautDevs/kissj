<?php

declare(strict_types=1);

namespace kissj\Participant;

enum DashboardSection: string
{
    case Details = 'details';
    case DealsAndPairing = 'dealsAndPairing';
    case Payment = 'payment';
    case MyProgrammes = 'myProgrammes';
}
