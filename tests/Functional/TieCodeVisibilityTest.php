<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Participant\TieCodeVisibility;
use kissj\User\UserRepository;
use kissj\User\UserStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AppTestCase;

class TieCodeVisibilityTest extends AppTestCase
{
    #[DataProvider('participants')]
    public function testTieCodeIsShownToTheRightParticipants(
        string $eventType,
        string $role,
        UserStatus $status,
        bool $isShown,
    ): void {
        $app = $this->getTestApp();
        $event = $this->getTypedTestEvent($app, $eventType, 'tie-code-' . $eventType);
        $participant = $this->createParticipantWithStatus($app, $role, $event, $status);

        self::assertSame(
            $isShown,
            $this->getService($app, TieCodeVisibility::class)
                ->isShownTo($this->getFreshParticipant($app, $participant)),
        );
    }

    /**
     * @return array<string, array{string, string, UserStatus, bool}>
     */
    public static function participants(): array
    {
        return [
            'open troop leader' => ['default', 'tl', UserStatus::Open, true],
            'closed troop leader' => ['default', 'tl', UserStatus::Closed, false],
            'approved troop leader without ticket transfer' => ['default', 'tl', UserStatus::Approved, false],
            'paid troop leader' => ['default', 'tl', UserStatus::Paid, true],
            'untied troop member' => ['default', 'tp', UserStatus::Open, true],
            'approved ist with ticket transfer' => ['korbo', 'ist', UserStatus::Approved, true],
            'paid ist with ticket transfer' => ['korbo', 'ist', UserStatus::Paid, false],
            'approved technical team leader with ticket transfer' => ['korbo', 'ttl', UserStatus::Approved, false],
            'ist of an event that shows it to ists' => ['obrok', 'ist', UserStatus::Open, true],
            'ist of an event that does not' => ['default', 'ist', UserStatus::Open, false],
        ];
    }

    #[DataProvider('tiedMemberStatuses')]
    public function testTieCodeIsNotShownToATiedTroopMember(UserStatus $status): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Paid);
        $member = $this->createParticipantWithStatus($app, 'tp', $event, $status);
        $this->tieToTroop($app, $member, $leader);

        self::assertFalse(
            $this->getService($app, TieCodeVisibility::class)->isShownTo($this->getFreshParticipant($app, $member)),
        );
    }

    public function testTieCodeIsNotShownToAMemberRegisteredByItsLeader(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTypedTestEvent($app, 'korbo', 'tie-code-korbo');
        $member = $this->createPatrolMemberOnEvent($app, $event, 'Vlk');
        $leaderUser = $member->getUserButNotNull();
        // the status in which a participant with its own user sees the code on an event with ticket transfer
        $leaderUser->status = UserStatus::Approved;
        $this->getService($app, UserRepository::class)->persist($leaderUser);

        self::assertFalse(
            $this->getService($app, TieCodeVisibility::class)->isShownTo($this->getFreshParticipant($app, $member)),
        );
    }

    /**
     * @return array<string, array{UserStatus}>
     */
    public static function tiedMemberStatuses(): array
    {
        return [
            'open' => [UserStatus::Open],
            'approved where ticket transfer is allowed' => [UserStatus::Approved],
            'paid' => [UserStatus::Paid],
        ];
    }
}
