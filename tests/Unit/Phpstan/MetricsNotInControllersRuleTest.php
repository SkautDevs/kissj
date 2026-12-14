<?php

declare(strict_types=1);

namespace Tests\Unit\Phpstan;

use kissj\Phpstan\MetricsNotInControllersRule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<MetricsNotInControllersRule>
 */
class MetricsNotInControllersRuleTest extends RuleTestCase
{
    protected function getRule(): MetricsNotInControllersRule
    {
        return new MetricsNotInControllersRule();
    }

    public function testReportsMetricCountInControllersOnly(): void
    {
        $this->analyse([__DIR__ . '/data/metrics-in-controller.php'], [
            [
                'Count a metric in the service that makes the change. A controller only presents.',
                15,
            ],
            [
                'Count a metric in the service that makes the change. A controller only presents.',
                27,
            ],
        ]);
    }
}
