<?php

declare(strict_types=1);

namespace Tests\Unit\Event\EventType;

use kissj\Event\ContentArbiter\ContentArbiterItem;
use kissj\Event\ContentArbiterTroopLeader;
use kissj\Event\EventType\EventTypeDefault;
use kissj\Event\EventType\Navigamus\EventTypeNavigamus;
use kissj\Event\EventType\Obrok\EventTypeObrok;
use PHPUnit\Framework\TestCase;

class SubcampOptionsTest extends TestCase
{
    public function testObrokSubcampOptions(): void
    {
        self::assertSame(
            [
                'orange' => 'detail.subcamp.orange',
                'green' => 'detail.subcamp.green',
                'purple' => 'detail.subcamp.purple',
                'white' => 'detail.subcamp.white',
            ],
            (new EventTypeObrok())->getSubcampOptions(),
        );
    }

    public function testSubcampLabelKeysSkipUnknownCodesAndKeepGivenOrder(): void
    {
        self::assertSame(
            ['detail.subcamp.green', 'detail.subcamp.orange'],
            (new EventTypeObrok())->getSubcampLabelKeys(['green', 'blue', 'orange']),
        );
    }

    public function testSubcampLabelKeyForSingleCode(): void
    {
        $eventType = new EventTypeObrok();

        self::assertSame('detail.subcamp.purple', $eventType->getSubcampLabelKey('purple'));
        self::assertNull($eventType->getSubcampLabelKey('blue'));
        self::assertNull($eventType->getSubcampLabelKey(null));
    }

    public function testCanonicalSubcampsKeepKnownCodesInOptionOrder(): void
    {
        self::assertSame(
            ['orange', 'green', 'white'],
            (new EventTypeObrok())->canonicalSubcamps(['white', 'blue', 'green', 'orange']),
        );
    }

    public function testNavigamusSubcampOptionsUnchanged(): void
    {
        $options = (new EventTypeNavigamus())->getSubcampOptions();

        self::assertCount(5, $options);
        foreach ($options as $code => $label) {
            self::assertSame($code, $label);
            self::assertStringStartsWith('detail.subcamp.', $code);
        }
        self::assertArrayHasKey('detail.subcamp.without', $options);
    }

    public function testNumericSubcampCodesKeepTheirKeys(): void
    {
        $eventType = new class () extends EventTypeDefault {
            #[\Override]
            public function getContentArbiterTroopLeader(): ContentArbiterTroopLeader
            {
                $ca = parent::getContentArbiterTroopLeader();
                $ca->subcamp->allowed = true;
                $ca->subcamp->options = ContentArbiterItem::selfMappedOptions(['1', '2']);

                return $ca;
            }
        };

        self::assertSame(
            [1 => '1', 2 => '2'],
            $eventType->getSubcampOptions(),
        );
    }

    public function testEventWithoutSubcampsHasNoOptions(): void
    {
        self::assertSame([], (new EventTypeDefault())->getSubcampOptions());
    }
}
