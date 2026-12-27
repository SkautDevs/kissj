<?php

declare(strict_types=1);

namespace Tests\Unit\Event\EventType;

use kissj\Application\DateTimeUtils;
use kissj\Event\EventType\EventTypeDefault;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class OrderDueDateTest extends TestCase
{
    #[DataProvider('dueDateProvider')]
    public function testOrderDueDate(?string $earliestProgrammeStart, string $eventEnd, string $expected): void
    {
        $dueDate = (new EventTypeDefault())->calculateOrderDueDate(
            DateTimeUtils::getDateTime('2027-06-01 12:00'),
            $earliestProgrammeStart === null ? null : DateTimeUtils::getDateTime($earliestProgrammeStart),
            DateTimeUtils::getDateTime($eventEnd),
        );

        self::assertSame($expected, $dueDate->format('Y-m-d H:i'));
    }

    /**
     * @return array<string, array{string|null, string, string}>
     */
    public static function dueDateProvider(): array
    {
        return [
            'programme starts later than in a week' => ['2027-06-20 10:00', '2027-06-30 00:00', '2027-06-08 12:00'],
            'programme starts within a week' => ['2027-06-05 10:00', '2027-06-30 00:00', '2027-06-05 10:00'],
            'programme has already started' => ['2027-05-30 10:00', '2027-06-03 00:00', '2027-06-08 12:00'],
            'programme starts right now' => ['2027-06-01 12:00', '2027-06-03 00:00', '2027-06-08 12:00'],
            'no programme, event ends within a week' => [null, '2027-06-03 00:00', '2027-06-03 00:00'],
            'no programme, event ends later than in a week' => [null, '2027-06-30 00:00', '2027-06-08 12:00'],
            'no programme, event is over' => [null, '2027-05-20 00:00', '2027-06-08 12:00'],
        ];
    }
}
