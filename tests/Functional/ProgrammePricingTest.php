<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Order\Price;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantRole;
use kissj\Participant\Patrol\PatrolLeader;
use kissj\Participant\Patrol\PatrolParticipant;
use kissj\Participant\TechnicalTeam\TechnicalTeamLeader;
use kissj\Participant\TechnicalTeam\TechnicalTeamParticipant;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammePricing;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class ProgrammePricingTest extends AppTestCase
{
    /**
     * @param array<string, int> $prices
     */
    #[DataProvider('priceProvider')]
    public function testPriceOfAProgramme(
        string $role,
        int $memberCount,
        array $prices,
        Price $expected,
        int $expectedTotal,
    ): void {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $participant = $this->createParticipantWithMembers($app, $event, $role, $memberCount);

        $price = $this->getService($app, ProgrammePricing::class)->getPrice(
            $this->createProgramme($event, $prices, ParticipantRole::all()),
            $participant,
        );

        self::assertEquals($expected, $price);
        self::assertSame($expectedTotal, $price->getTotal());
        self::assertSame($expectedTotal === 0, $price->isFree());
    }

    /**
     * @return array<string, array{string, int, array<string, int>, Price, int}>
     */
    public static function priceProvider(): array
    {
        return [
            'ist pays for themselves' => ['ist', 0, ['ist' => 150], new Price(150, 0, 0), 150],
            'patrol leader pays for the members' =>
                ['pl', 6, ['pl' => 200, 'pp' => 100], new Price(200, 100, 6), 800],
            'flat price for the whole patrol' => ['pl', 6, ['pl' => 900], new Price(900, 0, 6), 900],
            'only the patrol members have a price' => ['pl', 2, ['pp' => 100], new Price(0, 100, 2), 200],
            'patrol leader without members' => ['pl', 0, ['pl' => 200, 'pp' => 100], new Price(200, 100, 0), 200],
            'technical team leader pays for the members' =>
                ['ttl', 3, ['ttl' => 200, 'ttp' => 50, 'pp' => 100], new Price(200, 50, 3), 350],
            'troop leader pays only for themselves' =>
                ['tl', 5, ['tl' => 200, 'tp' => 100], new Price(200, 0, 0), 200],
            'troop participant pays for themselves' =>
                ['tp', 0, ['tl' => 200, 'tp' => 100], new Price(100, 0, 0), 100],
            'role without a price' => ['guest', 0, ['ist' => 150], new Price(0, 0, 0), 0],
        ];
    }

    public function testPatrolParticipantAloneIsAMemberPaidByTheLeader(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $member = $this->createPatrolMemberOnEvent($app, $event, 'priced member');

        self::assertEquals(
            new Price(0, 100, 1),
            $this->getService($app, ProgrammePricing::class)->getPrice(
                $this->createProgramme($event, ['pl' => 200, 'pp' => 100], ParticipantRole::all()),
                $member,
            ),
        );
    }

    public function testTechnicalTeamParticipantAloneIsAMemberPaidByTheLeader(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $leader = $this->createParticipantWithMembers($app, $event, 'ttl', 1);
        self::assertInstanceOf(TechnicalTeamLeader::class, $leader);

        self::assertEquals(
            new Price(0, 50, 1),
            $this->getService($app, ProgrammePricing::class)->getPrice(
                $this->createProgramme($event, ['ttl' => 200, 'ttp' => 50], ParticipantRole::all()),
                array_values($leader->technicalTeamParticipants)[0],
            ),
        );
    }

    public function testARoleTheProgrammeIsNotOfferedToCostsNothing(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $pricing = $this->getService($app, ProgrammePricing::class);
        $programme = $this->createProgramme(
            $event,
            ['ist' => 150, 'pl' => 200, 'pp' => 100],
            [ParticipantRole::PatrolLeader],
        );

        self::assertEquals(
            new Price(0, 0, 0),
            $pricing->getPrice($programme, $this->createParticipantWithMembers($app, $event, 'ist', 0)),
        );
        self::assertEquals(
            new Price(200, 0, 2),
            $pricing->getPrice($programme, $this->createParticipantWithMembers($app, $event, 'pl', 2)),
        );
    }

    public function testAnAutoenrolledProgrammeIsFree(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $programme = $this->createProgramme($event, ['pl' => 200, 'pp' => 100], ParticipantRole::all());
        $programme->isAutoenrolled = true;

        $price = $this->getService($app, ProgrammePricing::class)->getPrice(
            $programme,
            $this->createParticipantWithMembers($app, $event, 'pl', 2),
        );

        self::assertTrue($price->isFree());
        self::assertSame(0, $price->getTotal());
    }

    public function testMembersAreNotLoadedForAProgrammeThatCannotCost(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $programme = $this->createProgramme($event, ['pl' => 200, 'pp' => 100], ParticipantRole::all());
        $leader = $this->createParticipantWithMembers($app, $event, 'pl', 2);
        $queryCounter = $this->attachQueryCounter($app);

        $this->getService($app, ProgrammePricing::class)->getPrice($programme, $leader);

        self::assertCount(0, $queryCounter);
    }

    public function testAProgrammeIsFreeOnAnEventTypeWithoutPaidProgrammes(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));

        $price = $this->getService($app, ProgrammePricing::class)->getPrice(
            $this->createProgramme($event, ['pl' => 200, 'pp' => 100], ParticipantRole::all()),
            $this->createParticipantWithMembers($app, $event, 'pl', 2),
        );

        self::assertTrue($price->isFree());
        self::assertSame(0, $price->getTotal());
    }

    /**
     * @param array<string, int> $prices
     * @param list<ParticipantRole> $roles
     */
    #[DataProvider('paidProvider')]
    public function testProgrammeIsPaidWhenARoleItIsOfferedToPays(
        array $prices,
        array $roles,
        bool $isAutoenrolled,
        bool $expected,
    ): void {
        $app = $this->getTestApp();
        $programme = $this->createProgramme($this->getNavigamusTestEvent($app), $prices, $roles);
        $programme->isAutoenrolled = $isAutoenrolled;

        self::assertSame($expected, $this->getService($app, ProgrammePricing::class)->isPaid($programme));
    }

    /**
     * @return array<string, array{array<string, int>, list<ParticipantRole>, bool, bool}>
     */
    public static function paidProvider(): array
    {
        $roles = [ParticipantRole::Ist, ParticipantRole::PatrolLeader];

        return [
            'every role pays' => [['ist' => 150, 'pl' => 200], $roles, false, true],
            'one role pays' => [['pl' => 200], $roles, false, true],
            'no role pays' => [[], $roles, false, false],
            'only a role it is not offered to pays' => [['guest' => 100], $roles, false, false],
            'autoenrolled' => [['ist' => 150, 'pl' => 200], $roles, true, false],
        ];
    }

    public function testNoProgrammeIsPaidOnAnEventTypeWithoutPaidProgrammes(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));

        self::assertFalse($this->getService($app, ProgrammePricing::class)->isPaid(
            $this->createProgramme($event, ['ist' => 150], ParticipantRole::all()),
        ));
    }

    /**
     * @param array<string, int> $prices
     * @param list<ParticipantRole> $roles
     */
    private function createProgramme(Event $event, array $prices, array $roles): Programme
    {
        $programme = new Programme();
        $programme->event = $event;
        $programme->isAutoenrolled = false;
        $programme->roles = $roles;
        $programme->prices = $prices;

        return $programme;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createParticipantWithMembers(App $app, Event $event, string $role, int $memberCount): Participant
    {
        $leader = $this->getFreshParticipant(
            $app,
            $this->createParticipantWithRole($app->getContainer(), $role, $event),
        );
        for ($i = 0; $i < $memberCount; $i++) {
            $this->addMember($app, $event, $leader);
        }

        return $this->getFreshParticipant($app, $leader);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function addMember(App $app, Event $event, Participant $leader): void
    {
        if ($leader instanceof PatrolLeader) {
            $member = new PatrolParticipant();
            $member->patrolLeader = $leader;
            $this->getService($app, ParticipantRepository::class)->persist($member);

            return;
        }

        if ($leader instanceof TechnicalTeamLeader) {
            $member = new TechnicalTeamParticipant();
            $member->technicalTeamLeader = $leader;
            $this->getService($app, ParticipantRepository::class)->persist($member);

            return;
        }

        $this->createTroopMember($app, $event, $leader);
    }
}
