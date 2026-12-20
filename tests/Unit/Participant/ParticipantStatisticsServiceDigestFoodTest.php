<?php

declare(strict_types=1);

namespace Tests\Unit\Participant;

use kissj\Event\Event;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantStatisticsService;
use PHPUnit\Framework\TestCase;

class ParticipantStatisticsServiceDigestFoodTest extends TestCase
{
    public function testNullFoodBecomesNotSetAndGoesLast(): void
    {
        $service = $this->createService([
            '' => 3,
            'detail.foodVegetarian' => 2,
            'detail.foodGlutenFree' => 1,
            'detail.foodNoEventFood' => 4,
        ]);

        self::assertSame(
            [
                'detail.foodGlutenFree' => 1,
                'detail.foodNoEventFood' => 4,
                'detail.foodVegetarian' => 2,
                'foodStats-admin.notSet' => 3,
            ],
            $service->getDigestFoodStatistic(new Event()),
        );
    }

    public function testNoNotSetLineWithoutNullFood(): void
    {
        $service = $this->createService([
            'detail.foodVegetarian' => 2,
            'detail.foodGlutenFree' => 1,
        ]);

        self::assertSame(
            ['detail.foodGlutenFree' => 1, 'detail.foodVegetarian' => 2],
            $service->getDigestFoodStatistic(new Event()),
        );
    }

    public function testEmptyDigestStaysEmpty(): void
    {
        $service = $this->createService([]);

        self::assertSame([], $service->getDigestFoodStatistic(new Event()));
    }

    /**
     * @param array<string, int> $digest
     */
    private function createService(array $digest): ParticipantStatisticsService
    {
        $participantRepository = self::createStub(ParticipantRepository::class);
        $participantRepository->method('getDigestFoodStatistic')->willReturn($digest);

        return new ParticipantStatisticsService($participantRepository);
    }
}
