<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Participant\Participant;
use kissj\User\UserStatus;
use Tests\AppTestCase;

class TroopTieRefusalTest extends AppTestCase
{
    public function testParticipantTiesToOpenLeaderByTieCode(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTroopEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Open);
        $participant = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Open);
        $this->logIn($participant);

        $followed = $this->requestFollowingRedirects($this->createRequest(
            $this->urlFor($app, 'tie-tp-by-tp', $event),
            'POST',
            ['tieCode' => $leader->tieCode],
        ));

        self::assertSame(200, $followed->response->getStatusCode());
        self::assertSame(
            [[
                'type' => 'success',
                'message' => $this->translate($app, 'flash.success.troopParticipantTiedToTroopLeader'),
            ]],
            $followed->shownMessages,
        );
        self::assertSame($leader->id, $this->troopLeaderIdOf($app, $participant));
    }

    public function testLeaderTiesParticipantByTieCode(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTroopEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Open);
        $participant = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Open);
        $this->logIn($leader);

        $followed = $this->requestFollowingRedirects($this->createRequest(
            $this->urlFor($app, 'tie-tp-by-tl', $event),
            'POST',
            ['tieCode' => $participant->tieCode],
        ));

        self::assertSame(200, $followed->response->getStatusCode());
        self::assertSame(
            [[
                'type' => 'success',
                'message' => $this->translate($app, 'flash.success.troopParticipantTiedToTroopLeader'),
            ]],
            $followed->shownMessages,
        );
        self::assertSame($leader->id, $this->troopLeaderIdOf($app, $participant));
    }

    public function testParticipantCannotTieToLeaderWhoIsNotOpen(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTroopEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Closed);
        $participant = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Open);
        $this->logIn($participant);

        $followed = $this->requestFollowingRedirects($this->createRequest(
            $this->urlFor($app, 'tie-tp-by-tp', $event),
            'POST',
            ['tieCode' => $leader->tieCode],
        ));

        $this->assertRefusedTo($app, $followed, $event, 'dashboard', 'warning', 'flash.warning.troopLeaderNotOpen');
        self::assertCount(1, $followed->shownMessages);
        self::assertNull($this->troopLeaderIdOf($app, $participant));
    }

    public function testLeaderCannotTieParticipantAlreadyInTheTroop(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTroopEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Open);
        $participant = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Open);
        $this->tieToTroop($app, $participant, $leader);
        $this->logIn($leader);

        $followed = $this->requestFollowingRedirects($this->createRequest(
            $this->urlFor($app, 'tie-tp-by-tl', $event),
            'POST',
            ['tieCode' => $participant->tieCode],
        ));

        $this->assertRefusedTo(
            $app,
            $followed,
            $event,
            'dashboard',
            'warning',
            'flash.warning.troopParticipantHasTroopTieNotPossible',
        );
        self::assertCount(1, $followed->shownMessages);
        self::assertSame($leader->id, $this->troopLeaderIdOf($app, $participant));
    }

    public function testLeaderCannotTieParticipantFromAnotherTroop(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTroopEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Open);
        $otherLeader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Open);
        $participant = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Open);
        $this->tieToTroop($app, $participant, $otherLeader);
        $this->logIn($leader);

        $followed = $this->requestFollowingRedirects($this->createRequest(
            $this->urlFor($app, 'tie-tp-by-tl', $event),
            'POST',
            ['tieCode' => $participant->tieCode],
        ));

        $this->assertRefusedTo(
            $app,
            $followed,
            $event,
            'dashboard',
            'warning',
            'flash.warning.troopParticipantHasTroopTieNotPossible',
        );
        self::assertCount(1, $followed->shownMessages);
        self::assertSame($otherLeader->id, $this->troopLeaderIdOf($app, $participant));
    }

    public function testLeaderCannotTieParticipantWhoIsApproved(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTroopEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Open);
        $participant = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Approved);
        $this->logIn($leader);

        $followed = $this->requestFollowingRedirects($this->createRequest(
            $this->urlFor($app, 'tie-tp-by-tl', $event),
            'POST',
            ['tieCode' => $participant->tieCode],
        ));

        $this->assertRefusedTo(
            $app,
            $followed,
            $event,
            'dashboard',
            'warning',
            'flash.warning.troopParticipantCannotTieInStatus',
        );
        self::assertCount(1, $followed->shownMessages);
        self::assertNull($this->troopLeaderIdOf($app, $participant));
    }

    public function testLeaderTiesClosedParticipant(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTroopEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Open);
        $participant = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Closed);
        $this->logIn($leader);

        $followed = $this->requestFollowingRedirects($this->createRequest(
            $this->urlFor($app, 'tie-tp-by-tl', $event),
            'POST',
            ['tieCode' => $participant->tieCode],
        ));

        self::assertSame(
            [[
                'type' => 'success',
                'message' => $this->translate($app, 'flash.success.troopParticipantTiedToTroopLeader'),
            ]],
            $followed->shownMessages,
        );
        self::assertSame($leader->id, $this->troopLeaderIdOf($app, $participant));
    }

    private function logIn(Participant $participant): void
    {
        $_SESSION['user'] = ['id' => $participant->getUserButNotNull()->id];
    }
}
