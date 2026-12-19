<?php

declare(strict_types=1);

namespace Tests\Unit\Phpstan;

use kissj\Phpstan\EnvSettingsFromContainerOnlyAtBootRule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<EnvSettingsFromContainerOnlyAtBootRule>
 */
class EnvSettingsFromContainerOnlyAtBootRuleTest extends RuleTestCase
{
    protected function getRule(): EnvSettingsFromContainerOnlyAtBootRule
    {
        return new EnvSettingsFromContainerOnlyAtBootRule();
    }

    public function testReportsLookupOutsideBootAndTestsOnly(): void
    {
        $this->analyse([
            __DIR__ . '/data/env-settings-from-container.php',
            __DIR__ . '/../../../src/Application/ApplicationGetter.php',
            __DIR__ . '/../../../src/Application/Middleware.php',
        ], [
            [
                'Inject EnvSettings through the constructor. EnvSettings::fromContainer() is a service locator for '
                    . 'the app boot only (ApplicationGetter, Middleware).',
                13,
            ],
        ]);
    }
}
