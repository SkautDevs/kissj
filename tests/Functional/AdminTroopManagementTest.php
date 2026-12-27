<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Event\Event;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\Troop\TroopLeader;
use kissj\Participant\Troop\TroopParticipant;
use kissj\Payment\Payment;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentStatus;
use kissj\User\UserStatus;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Tests\AppTestCase;
use Tests\Support\FollowedRequest;

class AdminTroopManagementTest extends AppTestCase
{
    public function testTieTogetherTiesParticipantToLeader(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTroopEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Open);
        $participant = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Open);
        $this->loginAdminForEvent($app, $event);

        $followed = $this->requestFollowingRedirects(
            $this->tieRequest($app, $event, $leader->tieCode, $participant->tieCode),
        );

        self::assertSame($this->urlFor($app, 'admin-troop-management', $event), $followed->finalPath());
        self::assertSame(200, $followed->response->getStatusCode());
        self::assertSame(
            [['type' => 'success', 'message' => $this->translate($app, 'flash.success.troopTied')]],
            $followed->shownMessages,
        );
        self::assertSame($leader->id, $this->troopLeaderIdOf($app, $participant));
    }

    public function testUntieRemovesParticipantFromTroop(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTroopEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Open);
        $participant = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Open);
        $this->tieToTroop($app, $participant, $leader);
        $this->loginAdminForEvent($app, $event);

        $followed = $this->requestFollowingRedirects($this->untieRequest($app, $event, $participant->tieCode));

        self::assertSame($this->urlFor($app, 'admin-troop-management', $event), $followed->finalPath());
        self::assertSame(200, $followed->response->getStatusCode());
        self::assertSame(
            [['type' => 'success', 'message' => $this->translate($app, 'flash.success.participantUntied')]],
            $followed->shownMessages,
        );
        self::assertNull($this->troopLeaderIdOf($app, $participant));
    }

    public function testSwapMovesRolesTroopDataParticipantsAndPayments(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTroopEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Paid);
        $typedLeader = $this->getFreshParticipant($app, $leader);
        self::assertInstanceOf(TroopLeader::class, $typedLeader);
        $typedLeader->patrolName = 'Wolves';
        $typedLeader->subcamp = 'A';
        $this->getService($app, ParticipantRepository::class)->persist($typedLeader);
        $promoted = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Paid);
        $other = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Paid);
        $this->tieToTroop($app, $promoted, $leader);
        $this->tieToTroop($app, $other, $leader);
        $leaderPayment = $this->createFinancesPayment($app, $event, PaymentStatus::Paid, '100', participant: $leader);
        $promotedPayment = $this->createFinancesPayment(
            $app,
            $event,
            PaymentStatus::Paid,
            '200',
            participant: $promoted,
        );
        $this->loginAdminForEvent($app, $event);

        $followed = $this->requestFollowingRedirects(
            $this->createRequest(
                $this->urlFor($app, 'admin-swap-troop-leader', $event, ['participantId' => (string)$promoted->id]),
                'POST',
            ),
        );

        self::assertSame(
            $this->urlFor($app, 'admin-mend-participant', $event, ['participantId' => (string)$promoted->id]),
            $followed->finalPath(),
        );
        self::assertSame(200, $followed->response->getStatusCode());
        self::assertSame(
            [['type' => 'success', 'message' => $this->translate($app, 'flash.success.troopLeaderSwapped')]],
            $followed->shownMessages,
        );
        $newLeader = $this->getFreshParticipant($app, $promoted);
        self::assertInstanceOf(TroopLeader::class, $newLeader);
        self::assertSame('Wolves', $newLeader->patrolName);
        self::assertSame('A', $newLeader->subcamp);
        $demoted = $this->getFreshParticipant($app, $leader);
        self::assertInstanceOf(TroopParticipant::class, $demoted);
        self::assertSame($promoted->id, $demoted->troopLeader?->id);
        self::assertNull($demoted->subcamp);
        self::assertSame($promoted->id, $this->troopLeaderIdOf($app, $other));
        $payments = $this->getService($app, PaymentRepository::class);
        self::assertSame([$leaderPayment->id], $this->paymentIdsOf($payments->findRegistrationPayments($newLeader)));
        self::assertSame([$promotedPayment->id], $this->paymentIdsOf($payments->findRegistrationPayments($demoted)));
    }

    public function testTieTogetherWithUnknownLeaderIsRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTroopEvent($app);
        $participant = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Open);
        $this->loginAdminForEvent($app, $event);

        $followed = $this->requestFollowingRedirects(
            $this->tieRequest($app, $event, 'NOPE00', $participant->tieCode),
        );

        $this->assertOnlyRefusal($app, $followed, $event, 'flash.warning.troopLeaderNotFoundTieNotPossible');
        self::assertNull($this->troopLeaderIdOf($app, $participant));
    }

    public function testTieTogetherWithBothCodesWrongReportsOnlyTheLeader(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTroopEvent($app);
        $this->loginAdminForEvent($app, $event);

        $followed = $this->requestFollowingRedirects($this->tieRequest($app, $event, 'NOPE00', 'NOPE01'));

        $this->assertOnlyRefusal($app, $followed, $event, 'flash.warning.troopLeaderNotFoundTieNotPossible');
    }

    public function testTieTogetherToPaidLeaderIsRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTroopEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Paid);
        $participant = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Open);
        $this->loginAdminForEvent($app, $event);

        $followed = $this->requestFollowingRedirects(
            $this->tieRequest($app, $event, $leader->tieCode, $participant->tieCode),
        );

        $this->assertOnlyRefusal($app, $followed, $event, 'flash.warning.troopLeaderPaidTieNotPossible');
        self::assertNull($this->troopLeaderIdOf($app, $participant));
    }

    public function testTieTogetherWithUnknownParticipantIsRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTroopEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Open);
        $this->loginAdminForEvent($app, $event);

        $followed = $this->requestFollowingRedirects($this->tieRequest($app, $event, $leader->tieCode, 'NOPE01'));

        $this->assertOnlyRefusal($app, $followed, $event, 'flash.warning.troopParticipantNotFoundTieNotPossible');
    }

    public function testTieTogetherPaidParticipantIsRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTroopEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Open);
        $participant = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Paid);
        $this->loginAdminForEvent($app, $event);

        $followed = $this->requestFollowingRedirects(
            $this->tieRequest($app, $event, $leader->tieCode, $participant->tieCode),
        );

        $this->assertOnlyRefusal($app, $followed, $event, 'flash.warning.troopParticipantPaidTieNotPossible');
        self::assertNull($this->troopLeaderIdOf($app, $participant));
    }

    public function testTieTogetherParticipantWithTroopIsRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTroopEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Open);
        $otherLeader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Open);
        $participant = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Open);
        $this->tieToTroop($app, $participant, $otherLeader);
        $this->loginAdminForEvent($app, $event);

        $followed = $this->requestFollowingRedirects(
            $this->tieRequest($app, $event, $leader->tieCode, $participant->tieCode),
        );

        $this->assertOnlyRefusal($app, $followed, $event, 'flash.warning.troopParticipantHasTroopTieNotPossible');
        self::assertSame($otherLeader->id, $this->troopLeaderIdOf($app, $participant));
    }

    public function testUntieWithUnknownCodeIsRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTroopEvent($app);
        $this->loginAdminForEvent($app, $event);

        $followed = $this->requestFollowingRedirects($this->untieRequest($app, $event, 'NOPE01'));

        $this->assertOnlyRefusal($app, $followed, $event, 'flash.warning.troopParticipantNotFoundUntieNotPossible');
    }

    public function testUntiePaidParticipantIsRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTroopEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Open);
        $participant = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Paid);
        $this->tieToTroop($app, $participant, $leader);
        $this->loginAdminForEvent($app, $event);

        $followed = $this->requestFollowingRedirects($this->untieRequest($app, $event, $participant->tieCode));

        $this->assertOnlyRefusal($app, $followed, $event, 'flash.warning.troopParticipantPaidUntieNotPossible');
        self::assertSame($leader->id, $this->troopLeaderIdOf($app, $participant));
    }

    public function testSwapWithDifferentStatusesIsRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTroopEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Open);
        $participant = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Paid);
        $this->tieToTroop($app, $participant, $leader);
        $this->loginAdminForEvent($app, $event);

        $followed = $this->requestFollowingRedirects(
            $this->createRequest(
                $this->urlFor($app, 'admin-swap-troop-leader', $event, ['participantId' => (string)$participant->id]),
                'POST',
            ),
        );

        $this->assertOnlyRefusal($app, $followed, $event, 'flash.warning.troopSwapStatusMismatch');
        self::assertInstanceOf(TroopLeader::class, $this->getFreshParticipant($app, $leader));
        self::assertSame($leader->id, $this->troopLeaderIdOf($app, $participant));
    }

    public function testUntieButtonIsHiddenForPaidOrCancelledParticipant(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTroopEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Open);
        $open = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Open);
        $cancelled = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Cancelled);
        $this->tieToTroop($app, $open, $leader);
        $this->tieToTroop($app, $cancelled, $leader);
        $this->loginAdminForEvent($app, $event);

        $followed = $this->requestFollowingRedirects(
            $this->createRequest($this->urlFor($app, 'admin-troop-management', $event)),
        );

        $body = (string)$followed->response->getBody();
        self::assertStringContainsString('name="tieCodeParticipant" value="' . $open->tieCode . '"', $body);
        self::assertStringNotContainsString('name="tieCodeParticipant" value="' . $cancelled->tieCode . '"', $body);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function assertOnlyRefusal(App $app, FollowedRequest $followed, Event $event, string $key): void
    {
        $this->assertRefusedTo($app, $followed, $event, 'admin-dashboard', 'warning', $key);
        self::assertCount(1, $followed->shownMessages);
    }

    /**
     * @param array<Payment> $payments
     * @return list<int>
     */
    private function paymentIdsOf(array $payments): array
    {
        return array_values(array_map(static fn (Payment $payment): int => $payment->id, $payments));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function tieRequest(
        App $app,
        Event $event,
        string $leaderCode,
        string $participantCode,
    ): ServerRequestInterface {
        return $this->createRequest(
            $this->urlFor($app, 'admin-troop-tie-together', $event),
            'POST',
            ['tieCodeLeader' => $leaderCode, 'tieCodeParticipant' => $participantCode],
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function untieRequest(App $app, Event $event, string $participantCode): ServerRequestInterface
    {
        return $this->createRequest(
            $this->urlFor($app, 'admin-troop-untie', $event),
            'POST',
            ['tieCodeParticipant' => $participantCode],
        );
    }
}
