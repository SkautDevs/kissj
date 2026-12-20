<?php

declare(strict_types=1);

namespace Tests\Unit\Participant;

use kissj\Participant\DashboardSection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DashboardSectionTest extends TestCase
{
    #[DataProvider('provideSections')]
    public function testEverySectionHasPartial(DashboardSection $section): void
    {
        self::assertFileExists(
            __DIR__ . '/../../../src/Templates/translatable/participant/dashboard/' . $section->value . '.twig',
        );
    }

    /**
     * @return iterable<string, array{DashboardSection}>
     */
    public static function provideSections(): iterable
    {
        foreach (DashboardSection::cases() as $section) {
            yield $section->name => [$section];
        }
    }
}
