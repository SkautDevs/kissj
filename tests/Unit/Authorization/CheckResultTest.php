<?php

declare(strict_types=1);

namespace Tests\Unit\Authorization;

use kissj\Authorization\CheckResult;
use kissj\Authorization\Refusal;
use PHPUnit\Framework\TestCase;
use Tests\Support\TestRefusal;

class CheckResultTest extends TestCase
{
    public function testEmptyResultIsAllowed(): void
    {
        self::assertTrue((new CheckResult())->isAllowed());
    }

    public function testResultWithRefusalIsNotAllowed(): void
    {
        self::assertFalse((new CheckResult(refusals: [new Refusal(TestRefusal::Blocked)]))->isAllowed());
    }

    public function testResultWithOnlyNoticeIsAllowed(): void
    {
        self::assertTrue((new CheckResult(notices: [new Refusal(TestRefusal::Blocked)]))->isAllowed());
    }

    public function testRefusalCodesListsRefusalCodesInOrder(): void
    {
        $result = new CheckResult(refusals: [new Refusal(TestRefusal::Blocked), new Refusal(TestRefusal::RoleChanged)]);

        self::assertSame(['blocked', 'roleChanged'], $result->refusalCodes());
    }
}
