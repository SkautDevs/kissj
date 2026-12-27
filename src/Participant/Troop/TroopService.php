<?php

declare(strict_types=1);

namespace kissj\Participant\Troop;

use kissj\Authorization\RefusalException;
use kissj\Event\Event;
use kissj\Participant\ParticipantRole;
use kissj\Payment\Payment;
use kissj\Payment\PaymentRepository;
use kissj\User\UserStatus;
use LogicException;

readonly class TroopService
{
    public function __construct(
        private TroopLeaderRepository $troopLeaderRepository,
        private TroopParticipantRepository $troopParticipantRepository,
        private PaymentRepository $paymentRepository,
    ) {
    }

    public function tieTroopParticipantToTroopLeader(
        TroopParticipant $troopParticipant,
        TroopLeader $troopLeader,
    ): void {
        if ($troopLeader->getUserButNotNull()->status !== UserStatus::Open) {
            throw new RefusalException(TroopRefusal::LeaderNotOpen);
        }

        if ($troopParticipant->getUserButNotNull()->status->canTieToTroop() === false) {
            throw new RefusalException(TroopRefusal::ParticipantCannotTie);
        }

        if ($troopParticipant->troopLeader !== null) {
            throw new RefusalException(TroopRefusal::ParticipantHasTroop);
        }

        $troopParticipant->troopLeader = $troopLeader;
        $this->troopParticipantRepository->persist($troopParticipant);
    }

    public function troopParticipantBelongsTroopLeader(
        TroopParticipant $troopParticipant,
        TroopLeader $troopLeader,
    ): bool {
        return $troopParticipant->troopLeader?->id === $troopLeader->id;
    }

    public function untieTroopParticipant(int $participantId): TroopParticipant
    {
        $troopParticipant = $this->troopParticipantRepository->get($participantId);
        $troopParticipant->troopLeader = null;
        $this->troopParticipantRepository->persist($troopParticipant);

        return $troopParticipant;
    }

    public function tieTogether(string $troopLeaderCode, string $troopParticipantCode, Event $event): void
    {
        $troopLeader = $this->troopLeaderRepository->findTroopLeaderFromTieCode($troopLeaderCode, $event);
        if ($troopLeader === null) {
            throw new RefusalException(TroopRefusal::LeaderNotFound);
        }

        if ($troopLeader->getUserButNotNull()->status->isPaidOrCancelled()) {
            throw new RefusalException(TroopRefusal::LeaderPaid);
        }

        $troopParticipant = $this->troopParticipantRepository->findTroopParticipantFromTieCode(
            $troopParticipantCode,
            $event,
        );
        if ($troopParticipant === null) {
            throw new RefusalException(TroopRefusal::ParticipantNotFound);
        }

        if ($troopParticipant->getUserButNotNull()->status->isPaidOrCancelled()) {
            throw new RefusalException(TroopRefusal::ParticipantPaid);
        }

        if ($troopParticipant->troopLeader !== null) {
            throw new RefusalException(TroopRefusal::ParticipantHasTroop);
        }

        $troopParticipant->troopLeader = $troopLeader;
        $this->troopParticipantRepository->persist($troopParticipant);
    }

    public function untie(string $troopParticipantCode, Event $event): void
    {
        $troopParticipant = $this->troopParticipantRepository->findTroopParticipantFromTieCode(
            $troopParticipantCode,
            $event,
        );
        if ($troopParticipant === null) {
            throw new RefusalException(TroopRefusal::UntieParticipantNotFound);
        }

        if ($troopParticipant->getUserButNotNull()->status->isPaidOrCancelled()) {
            throw new RefusalException(TroopRefusal::UntieParticipantPaid);
        }

        $troopParticipant->troopLeader = null;
        $this->troopParticipantRepository->persist($troopParticipant);
    }

    public function swapTroopLeaderWithParticipant(TroopParticipant $troopParticipant): void
    {
        $troopLeader = $troopParticipant->troopLeader;
        if ($troopLeader === null) {
            throw new LogicException('Cannot swap: participant has no troop leader');
        }

        if ($troopLeader->getUserButNotNull()->status !== $troopParticipant->getUserButNotNull()->status) {
            throw new RefusalException(TroopRefusal::SwapStatusMismatch);
        }

        // collect data before mutations, exclude the participant being promoted
        $existingParticipants = array_filter(
            $troopLeader->troopParticipants,
            fn (TroopParticipant $tp) => $tp->id !== $troopParticipant->id,
        );
        $oldLeaderPayments = $this->paymentRepository->findRegistrationPayments($troopLeader);
        $newLeaderPayments = $this->paymentRepository->findRegistrationPayments($troopParticipant);

        $this->troopLeaderRepository->transactional(
            fn () => $this->executeSwap(
                $troopParticipant,
                $troopLeader,
                $existingParticipants,
                $oldLeaderPayments,
                $newLeaderPayments,
            ),
        );
    }

    /**
     * @param TroopParticipant[] $existingParticipants
     * @param Payment[] $oldLeaderPayments
     * @param Payment[] $newLeaderPayments
     */
    private function executeSwap(
        TroopParticipant $troopParticipant,
        TroopLeader $troopLeader,
        array $existingParticipants,
        array $oldLeaderPayments,
        array $newLeaderPayments,
    ): void {
        $troopParticipantId = $troopParticipant->id;
        $troopLeaderId = $troopLeader->id;

        $patrolName = $troopLeader->patrolName;
        $subcamp = $troopLeader->subcamp;

        $troopParticipant->troopLeader = null;
        $troopParticipant->role = ParticipantRole::TroopLeader;
        $this->troopParticipantRepository->persist($troopParticipant);

        $troopLeader->role = ParticipantRole::TroopParticipant;
        $troopLeader->patrolName = null;
        $troopLeader->subcamp = null;
        $this->troopLeaderRepository->persist($troopLeader);

        // refetch to get correct entity types and avoid fail ORM typecheck
        $newLeader = $this->troopLeaderRepository->get($troopParticipantId);
        if (!$newLeader instanceof TroopLeader) {
            throw new LogicException('refetched entity is not TroopLeader after role mutation');
        }
        $newLeader->patrolName = $patrolName;
        $newLeader->subcamp = $subcamp;
        $this->troopLeaderRepository->persist($newLeader);

        $demotedParticipant = $this->troopParticipantRepository->get($troopLeaderId);
        if (!$demotedParticipant instanceof TroopParticipant) {
            throw new LogicException('refetched entity is not TroopParticipant after role mutation');
        }

        // switch participants to new leader
        foreach ($existingParticipants as $tp) {
            $tp->troopLeader = $newLeader;
            $this->troopParticipantRepository->persist($tp);
        }

        // switch old leader to new leader
        $demotedParticipant->troopLeader = $newLeader;
        $this->troopParticipantRepository->persist($demotedParticipant);

        // switch payments to new leader
        foreach ($oldLeaderPayments as $payment) {
            $payment->participant = $newLeader;
            $this->paymentRepository->persist($payment);
        }
        foreach ($newLeaderPayments as $payment) {
            $payment->participant = $demotedParticipant;
            $this->paymentRepository->persist($payment);
        }
    }
}
