<?php

declare(strict_types=1);

namespace kissj\ApiClient;

enum ApiClientType: string
{
    case Entry = 'entry';
    case Security = 'security';
    case Medical = 'medical';
    case Event = 'event';
}
