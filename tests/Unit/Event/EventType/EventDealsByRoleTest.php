<?php

declare(strict_types=1);

namespace Tests\Unit\Event\EventType;

use kissj\Event\EventType\Cej\EventTypeCej;
use kissj\Event\EventType\EventTypeDefault;
use kissj\Event\EventType\EventType;
use kissj\Event\EventType\Navigamus\EventTypeNavigamus;
use kissj\Event\EventType\Obrok\EventTypeObrok;
use kissj\Participant\ParticipantRole;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EventDealsByRoleTest extends TestCase
{
    /**
     * @return list<array{string}>
     */
    public static function rolesWithTheDeal(): array
    {
        return [['pl'], ['tl'], ['tp'], ['ist'], ['ot'], ['ttl'], ['ttp']];
    }

    /**
     * @return list<array{string}>
     */
    public static function rolesWithoutDeals(): array
    {
        return [['pp'], ['guest']];
    }

    /**
     * @return list<array{string}>
     */
    public static function allRoles(): array
    {
        return [...self::rolesWithTheDeal(), ...self::rolesWithoutDeals()];
    }

    #[DataProvider('rolesWithTheDeal')]
    public function testNavigamusOffersTheTrainingToThisRole(string $role): void
    {
        $this->assertOffersTheTraining(new EventTypeNavigamus(), $role, 'navigamus');
    }

    #[DataProvider('rolesWithTheDeal')]
    public function testObrokOffersTheTrainingToThisRole(string $role): void
    {
        $this->assertOffersTheTraining(new EventTypeObrok(), $role, 'obrok');
    }

    #[DataProvider('rolesWithoutDeals')]
    public function testNavigamusOffersNothingToThisRole(string $role): void
    {
        $this->assertOffersNothing(new EventTypeNavigamus(), $role);
    }

    #[DataProvider('rolesWithoutDeals')]
    public function testObrokOffersNothingToThisRole(string $role): void
    {
        $this->assertOffersNothing(new EventTypeObrok(), $role);
    }

    #[DataProvider('allRoles')]
    public function testDefaultOffersNothing(string $role): void
    {
        $this->assertOffersNothing(new EventTypeDefault(), $role);
    }

    #[DataProvider('allRoles')]
    public function testCejOffersNothing(string $role): void
    {
        $this->assertOffersNothing(new EventTypeCej(), $role);
    }

    private function assertOffersTheTraining(EventType $eventType, string $role, string $eventSpecificRoute): void
    {
        $deals = $eventType->getEventDeals(ParticipantRole::from($role));

        self::assertCount(1, $deals);
        self::assertSame('sfh', $deals[0]->slug);
        self::assertSame('https://skautdevs.github.io/sfh-velke-akce/' . $eventSpecificRoute . '/', $deals[0]->address);
        self::assertTrue($eventType->isDealRequired(ParticipantRole::from($role), 'sfh'));
        self::assertFalse($eventType->isDealRequired(ParticipantRole::from($role), 'other'));
    }

    private function assertOffersNothing(EventType $eventType, string $role): void
    {
        self::assertSame([], $eventType->getEventDeals(ParticipantRole::from($role)));
        self::assertFalse($eventType->isDealRequired(ParticipantRole::from($role), 'sfh'));
    }
}
