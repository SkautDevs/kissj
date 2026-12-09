<?php

declare(strict_types=1);

namespace Tests\Unit\ApiClient;

use kissj\ApiClient\ApiClient;
use kissj\Application\DateTimeUtils;
use PHPUnit\Framework\TestCase;

class ApiClientTest extends TestCase
{
    public function testClientWithoutEndIsCurrent(): void
    {
        $client = new ApiClient();
        $client->validUntil = null;

        self::assertTrue($client->isCurrent(DateTimeUtils::getDateTime('2027-01-10 12:00:00')));
    }

    public function testClientEndingLaterIsCurrent(): void
    {
        $client = new ApiClient();
        $client->validUntil = DateTimeUtils::getDateTime('2027-01-10 12:00:01');

        self::assertTrue($client->isCurrent(DateTimeUtils::getDateTime('2027-01-10 12:00:00')));
    }

    public function testClientEndedEarlierOrNowIsNotCurrent(): void
    {
        $now = DateTimeUtils::getDateTime('2027-01-10 12:00:00');
        $client = new ApiClient();

        $client->validUntil = DateTimeUtils::getDateTime('2027-01-10 11:59:59');
        self::assertFalse($client->isCurrent($now));

        $client->validUntil = $now;
        self::assertFalse($client->isCurrent($now));
    }
}
