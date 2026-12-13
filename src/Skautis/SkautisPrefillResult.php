<?php

declare(strict_types=1);

namespace kissj\Skautis;

enum SkautisPrefillResult
{
    case Prefilled;
    case NotLoggedIn;
    case SkautisError;
}
