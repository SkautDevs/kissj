<?php

declare(strict_types=1);

namespace Tests\Unit\Event\EventType;

use kissj\Event\EventType\EventTypeDefault;
use PHPUnit\Framework\TestCase;

class EventTypeDefaultTest extends TestCase
{
    public function testOffersOnlyCzech(): void
    {
        self::assertSame(['cs' => '🇨🇿 Česky'], (new EventTypeDefault())->getLanguages());
    }

    public function testAllowsOnlySkautisLogin(): void
    {
        $eventType = new EventTypeDefault();

        self::assertTrue($eventType->isLoginSkautisAllowed());
        self::assertFalse($eventType->isLoginEmailAllowed());
    }

    public function testEnforcesActiveSkautisMembership(): void
    {
        self::assertTrue((new EventTypeDefault())->enforceActiveSkautisMembership());
    }

    public function testDoesNotAllowPaidProgrammes(): void
    {
        self::assertFalse((new EventTypeDefault())->isPaidProgrammesAllowed());
    }

    public function testDefaultUsesGenericFaviconAndThemeColors(): void
    {
        $eventType = new EventTypeDefault();
        self::assertSame('favicon-16x16.png', $eventType->getFaviconNameWithoutLeadingSlash());
        self::assertNull($eventType->getAppleTouchIconNameWithoutLeadingSlash());
        self::assertSame('#255C9E', $eventType->getThemeColorLight());
        self::assertSame('#0b1426', $eventType->getThemeColorDark());
    }
}
