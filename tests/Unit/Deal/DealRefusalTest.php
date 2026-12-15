<?php

declare(strict_types=1);

namespace Tests\Unit\Deal;

use kissj\Deal\DealRefusal;
use PHPUnit\Framework\TestCase;

class DealRefusalTest extends TestCase
{
    public function testUnknownDealHasItsCodeKeyStatusAndSeverity(): void
    {
        self::assertSame('unknownDeal', DealRefusal::UnknownDeal->code());
        self::assertSame('flash.warning.dealUnknown', DealRefusal::UnknownDeal->translationKey());
        self::assertSame(404, DealRefusal::UnknownDeal->httpStatus());
        self::assertSame('warning', DealRefusal::UnknownDeal->severity()->value);
    }

    public function testUnknownTokenHasItsCodeKeyStatusAndSeverity(): void
    {
        self::assertSame('unknownToken', DealRefusal::UnknownToken->code());
        self::assertSame('flash.warning.dealTokenUnknown', DealRefusal::UnknownToken->translationKey());
        self::assertSame(404, DealRefusal::UnknownToken->httpStatus());
        self::assertSame('warning', DealRefusal::UnknownToken->severity()->value);
    }
}
