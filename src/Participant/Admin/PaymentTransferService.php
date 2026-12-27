<?php

declare(strict_types=1);

namespace kissj\Participant\Admin;

use kissj\Authorization\CheckResult;
use kissj\Authorization\Refusal;
use kissj\Authorization\RefusalException;
use kissj\Mailer\Mailer;
use kissj\Order\OrderReleaseCause;
use kissj\Order\OrderService;
use kissj\Order\ReleasedOrder;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\Patrol\PatrolLeader;
use kissj\Participant\TechnicalTeam\TechnicalTeamLeader;
use kissj\Participant\Troop\TroopLeader;
use kissj\Participant\Troop\TroopParticipant;
use kissj\Payment\Payment;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentService;
use kissj\Payment\PaymentSource;
use kissj\Payment\PaymentStatus;
use kissj\Programme\ProgrammeEnrolmentService;
use kissj\Telemetry\MetricName;
use kissj\Telemetry\Metrics;
use kissj\User\UserRepository;
use kissj\User\UserStatus;
use Psr\Log\LoggerInterface;

readonly class PaymentTransferService
{
    public function __construct(
        private UserRepository $userRepository,
        private ParticipantRepository $participantRepository,
        private PaymentRepository $paymentRepository,
        private PaymentService $paymentService,
        private Mailer $mailer,
        private OrderService $orderService,
        private LoggerInterface $logger,
        private Metrics $metrics,
        private ProgrammeEnrolmentService $programmeEnrolmentService,
    ) {
    }

    public function checkPaymentTransfer(?Participant $participantFrom, ?Participant $participantTo): CheckResult
    {
        if ($participantFrom === null || $participantTo === null) {
            return new CheckResult([new Refusal(PaymentTransferRefusal::ParticipantMissing)]);
        }

        if ($participantFrom->id === $participantTo->id) {
            return new CheckResult([new Refusal(PaymentTransferRefusal::SameParticipant)]);
        }

        if ($participantFrom->hasOwnUser() === false || $participantTo->hasOwnUser() === false) {
            return new CheckResult([new Refusal(PaymentTransferRefusal::GroupMemberNotSupported)]);
        }

        $refusals = [];

        if ($participantFrom->role !== $participantTo->role) {
            $refusals[] = new Refusal(PaymentTransferRefusal::DifferentRole);
        }

        if ($participantFrom->getUserButNotNull()->status !== UserStatus::Paid) {
            $refusals[] = new Refusal(PaymentTransferRefusal::SenderNotPaid);
        }

        // a zero-price registration is Paid with no Payment row; without this the transfer is offered
        // and then always fails inside handlePayments
        if (
            $participantFrom instanceof TroopParticipant === false
            && $participantFrom->getFirstPaidPayment() === null
        ) {
            $refusals[] = new Refusal(PaymentTransferRefusal::SenderHasNoPayment);
        }

        $statusTo = $participantTo->getUserButNotNull()->status;
        if ($statusTo->isPaidOrCancelled()) {
            $refusals[] = new Refusal(PaymentTransferRefusal::RecipientPaidOrCancelled);
        } elseif ($statusTo !== UserStatus::Approved) {
            $refusals[] = new Refusal(PaymentTransferRefusal::RecipientNotApproved);
        }

        if ($participantTo instanceof TroopLeader && $participantTo->getTroopParticipantsCount() > 0) {
            $refusals[] = new Refusal(PaymentTransferRefusal::RecipientLeaderHasParticipants);
        }

        if ($participantTo instanceof TroopParticipant && $participantTo->troopLeader !== null) {
            $refusals[] = new Refusal(PaymentTransferRefusal::RecipientHasTroop);
        }

        if ($participantFrom instanceof PatrolLeader || $participantTo instanceof PatrolLeader) {
            $refusals[] = new Refusal(PaymentTransferRefusal::PatrolLeaderNotSupported);
        }

        if ($participantFrom instanceof TechnicalTeamLeader || $participantTo instanceof TechnicalTeamLeader) {
            $refusals[] = new Refusal(PaymentTransferRefusal::TechnicalTeamLeaderNotSupported);
        }

        $notices = [];
        if ($participantFrom->scarf !== $participantTo->scarf) {
            $notices[] = new Refusal(PaymentTransferRefusal::DifferentScarfs);
        }

        return new CheckResult($refusals, $notices);
    }

    public function transferPayment(Participant $participantFrom, Participant $participantTo): void
    {
        $check = $this->checkPaymentTransfer($participantFrom, $participantTo);
        if ($check->isAllowed() === false) {
            $this->refuse(
                $participantFrom,
                $participantTo,
                $check->refusalCodes(),
            );
        }

        // wrap in a transaction so any later abort (e.g. missing paid payment) rolls back the status claims,
        // never leaving a half-transferred giver/recipient pair;
        $releasedOrders = $this->userRepository->transactional(
            fn (): array => $this->transferPaymentAtomically($participantFrom, $participantTo),
        );

        $this->orderService->notifyReleased($releasedOrders, OrderReleaseCause::TicketTransferred);
        $this->mailer->sendPaymentTransferedToYou($participantTo);
        $this->mailer->sendPaymentTransferedFromYou($participantFrom);
    }

    /**
     * @param list<string> $reasonCodes
     */
    private function refuse(Participant $participantFrom, Participant $participantTo, array $reasonCodes): never
    {
        $this->logger->warning('Refused payment transfer', [
            'fromParticipantId' => $participantFrom->id,
            'toParticipantId' => $participantTo->id,
            'reasons' => $reasonCodes,
        ]);

        throw new RefusalException(PaymentTransferRefusal::TransferFailed);
    }

    /**
     *  - Move the paid payment From To
     *  - Cancel all waiting registration payments To (the ticket-transfer email covers it, no separate cancel email)
     *  - Move the paid programmes From To, with their orders
     *  - Free the remaining programme enrolments of From (emails about their orders are sent after commit)
     *  - Set From as open (his payment-transfer email is sent after commit)
     *  - Set To as paid (his ticket-transfer email carrying the entry QR code is sent after commit)
     *  - Handle scarf correction on To
     *
     * @return list<ReleasedOrder>
     */
    private function transferPaymentAtomically(Participant $participantFrom, Participant $participantTo): array
    {
        $userFrom = $participantFrom->getUserButNotNull();
        $userTo = $participantTo->getUserButNotNull();

        $this->participantRepository->lockInIdOrder($participantFrom, $participantTo);

        if ($this->userRepository->claimStatusChange($userFrom, UserStatus::Paid, UserStatus::Open) === false) {
            $this->refuse($participantFrom, $participantTo, [PaymentTransferRefusal::SenderNotPaid->code()]);
        }

        if ($this->userRepository->claimStatusChange($userTo, UserStatus::Approved, UserStatus::Paid) === false) {
            $this->refuse($participantFrom, $participantTo, [PaymentTransferRefusal::RecipientNotApproved->code()]);
        }

        $this->programmeEnrolmentService->movePaidProgrammes($participantFrom, $participantTo);
        $releasedOrders = $this->programmeEnrolmentService->freeAllProgrammes($participantFrom);

        $transferredPayment = $this->handlePayments($participantFrom, $participantTo);

        foreach ($participantTo->getRegistrationPayments() as $payment) {
            if ($payment->status === PaymentStatus::Waiting) {
                $this->paymentService->cancelPayment($payment, PaymentSource::Transfer);
            }
        }

        if ($participantFrom->scarf !== $participantTo->scarf) {
            $participantTo->scarf = $participantFrom->scarf;
        }

        if (
            $participantFrom instanceof TroopParticipant
            && $participantTo instanceof TroopParticipant
        ) {
            $participantTo->troopLeader = $participantFrom->troopLeader;
            $participantFrom->troopLeader = null;
        }

        if (
            $participantFrom instanceof TroopLeader
            && $participantTo instanceof TroopLeader
        ) {
            if ($participantTo->getTroopParticipantsCount() > 0) {
                throw new \RuntimeException('Troop leader has participants');
            }

            foreach ($participantFrom->troopParticipants as $troopParticipant) {
                $troopParticipant->troopLeader = $participantTo;
                $this->participantRepository->persist($troopParticipant);
            }

            $participantTo->subcamp = $participantFrom->subcamp;
            $participantFrom->subcamp = null;
        }

        $registrationPayDateFrom = $participantFrom->registrationPayDate;
        $participantFrom->registrationPayDate = $participantTo->registrationPayDate;
        $participantTo->registrationPayDate = $registrationPayDateFrom;

        $this->participantRepository->persist($participantFrom);
        $this->participantRepository->persist($participantTo);
        $this->userRepository->persist($userFrom);
        $this->userRepository->persist($userTo);

        $this->logger->info('Transferred payment between participants', [
            'paymentId' => $transferredPayment?->id,
            'fromUserId' => $userFrom->id,
            'toUserId' => $userTo->id,
        ]);
        $this->metrics->count(MetricName::PaymentsTransferred, 1);

        return $releasedOrders;
    }

    private function handlePayments(
        Participant $participantFrom,
        Participant $participantTo,
    ): ?Payment {
        if ($participantFrom instanceof TroopParticipant) {
            // Troop Participant has no payments by itself, it is handled by Troop Leader
            return null;
        }

        $correctPayment = $participantFrom->getFirstPaidPayment();
        if ($correctPayment === null) {
            throw new \RuntimeException('Payment marked as paid was not found with participant marked as paid');
        }

        $correctPayment->participant = $participantTo;
        $this->paymentRepository->persist($correctPayment);

        return $correctPayment;
    }
}
