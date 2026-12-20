<?php

declare(strict_types=1);

namespace Tests\Unit\Deal;

use kissj\Deal\DealRepository;
use kissj\Deal\DealService;
use kissj\Deal\ParticipantDeal;
use PHPUnit\Framework\TestCase;

class DealServiceIsDealMissingTest extends TestCase
{
    public function testEmptyListHasNoMissingDeal(): void
    {
        self::assertFalse($this->service()->isDealMissing([], 'sfh'));
    }

    public function testUndoneDealOfTheSlugIsMissing(): void
    {
        self::assertTrue($this->service()->isDealMissing([new ParticipantDeal('sfh', false, null, null)], 'sfh'));
    }

    public function testDoneDealOfTheSlugIsNotMissing(): void
    {
        self::assertFalse($this->service()->isDealMissing([new ParticipantDeal('sfh', true, null, null)], 'sfh'));
    }

    public function testUndoneDealOfAnotherSlugIsNotMissing(): void
    {
        self::assertFalse($this->service()->isDealMissing([new ParticipantDeal('other', false, null, null)], 'sfh'));
    }

    private function service(): DealService
    {
        return new DealService(self::createStub(DealRepository::class));
    }
}
