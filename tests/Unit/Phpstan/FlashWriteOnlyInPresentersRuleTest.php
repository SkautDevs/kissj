<?php

declare(strict_types=1);

namespace Tests\Unit\Phpstan;

use kissj\Phpstan\FlashWriteOnlyInPresentersRule;
use PHPStan\Testing\RuleTestCase;

/**
 * @extends RuleTestCase<FlashWriteOnlyInPresentersRule>
 */
class FlashWriteOnlyInPresentersRuleTest extends RuleTestCase
{
    protected function getRule(): FlashWriteOnlyInPresentersRule
    {
        return new FlashWriteOnlyInPresentersRule();
    }

    public function testReportsFlashWriteOutsideControllersAndPresentersOnly(): void
    {
        $this->analyse([__DIR__ . '/data/flash-write.php'], [
            [
                'Write flash messages only in a controller or a presenter. A service returns a result or throws a '
                    . 'refusal.',
                17,
            ],
            [
                'Write flash messages only in a controller or a presenter. A service returns a result or throws a '
                    . 'refusal.',
                29,
            ],
            [
                'Write flash messages only in a controller or a presenter. A service returns a result or throws a '
                    . 'refusal.',
                41,
            ],
        ]);
    }
}
