<?php

declare(strict_types=1);

namespace kissj\Participant;

use kissj\Application\DateTimeUtils;
use kissj\Authorization\RefusalException;
use kissj\Event\AbstractContentArbiter;
use kissj\Event\ContentArbiter\ContentArbiterItem;
use kissj\Event\ContentArbiter\ContentArbiterItemType;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Mailer\Mailer;
use kissj\Order\OrderReleaseCause;
use kissj\Order\OrderService;
use kissj\Participant\Patrol\PatrolLeader;
use kissj\Participant\Patrol\PatrolParticipant;
use kissj\Participant\Patrol\PatrolsRoster;
use kissj\Participant\Patrol\SinglePatrolRoster;
use kissj\Participant\TechnicalTeam\TechnicalTeamLeader;
use kissj\Participant\Troop\TroopLeader;
use kissj\Participant\Troop\TroopParticipant;
use kissj\Participant\Troop\TroopParticipantRepository;
use kissj\Payment\Payment;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentRefusal;
use kissj\Payment\PaymentService;
use kissj\Payment\PaymentSource;
use kissj\Payment\PaymentStatus;
use kissj\Programme\ProgrammeEnrolmentService;
use kissj\Telemetry\MetricName;
use kissj\Telemetry\Metrics;
use kissj\User\UserLoginType;
use kissj\User\UserRepository;
use kissj\User\UserService;
use kissj\User\UserStatus;

readonly class ParticipantService
{
    public function __construct(
        private ParticipantRepository $participantRepository,
        private TroopParticipantRepository $troopParticipantRepository,
        private PaymentService $paymentService,
        private UserService $userService,
        private Mailer $mailer,
        private OrderService $orderService,
        private Metrics $metrics,
        private TshirtService $tshirtService,
        private EventRepository $eventRepository,
        private UserRepository $userRepository,
        private ProgrammeEnrolmentService $programmeEnrolmentService,
        private PaymentRepository $paymentRepository,
        private CancellationPolicy $cancellationPolicy,
    ) {
    }

    /**
     * @param array<string, string|null> $params
     * @param list<ContentArbiterItem>   $allowedItems
     */
    public function addParamsIntoParticipant(Participant $participant, array $params, array $allowedItems): Participant
    {
        $this->applyItemsFromParams($participant, $params, $allowedItems);
        $this->participantRepository->persist($participant);

        return $participant;
    }

    /**
     * @param array<string, string|null> $params
     * @param list<ContentArbiterItem>   $editableItems
     */
    public function updateEditableAfterLockFields(
        Participant $participant,
        array $params,
        array $editableItems,
    ): Participant {
        $this->applyItemsFromParams($participant, $params, $editableItems);
        $this->participantRepository->persist($participant);
        $this->metrics->count(
            MetricName::RegistrationsEditedAfterLock,
            1,
            ['role' => $participant->getRoleOrFail()->value],
        );

        return $participant;
    }

    /**
     * @param array<string, string|null> $params
     * @param list<ContentArbiterItem>   $allowedItems
     */
    public function changeDetailsByAdmin(Participant $participant, array $params, array $allowedItems): Participant
    {
        $this->applyItemsFromParams($participant, $params, $allowedItems);
        $this->participantRepository->persist($participant);
        $this->metrics->count(MetricName::ParticipantsAdminEdited, 1);

        return $participant;
    }

    /**
     * @param array<string, string|null> $params
     * @param list<ContentArbiterItem>   $items
     */
    private function applyItemsFromParams(Participant $participant, array $params, array $items): void
    {
        foreach ($items as $item) {
            if ($item->type === ContentArbiterItemType::File) {
                continue; // uploads go through ParticipantFileService::handleUploadedFiles
            }

            $slug = $item->slug;

            match ($slug) {
                'birthDate' => (function () use ($params, $participant): void {
                    if (array_key_exists('birthDate', $params) && $params['birthDate'] !== null) {
                        $participant->birthDate = DateTimeUtils::getDateTime($params['birthDate']);
                    }
                })(),
                'arrivalDate' => (function () use ($params, $participant): void {
                    if (array_key_exists('arrivalDate', $params) && $params['arrivalDate'] !== null) {
                        $participant->arrivalDate = DateTimeUtils::getDateTime($params['arrivalDate']);
                    }
                })(),
                'departureDate' => (function () use ($params, $participant): void {
                    if (array_key_exists('departureDate', $params) && $params['departureDate'] !== null) {
                        $participant->departureDate = DateTimeUtils::getDateTime($params['departureDate']);
                    }
                })(),
                'tshirt' => (function () use ($params, $participant): void {
                    $participant->setTshirt($params['tshirtShape'] ?? null, $params['tshirtSize'] ?? null);
                })(),
                'preferredPosition' => (function () use ($params, $participant): void {
                    $rawPreferredPosition = $params['preferredPosition'] ?? [];
                    /** @var list<string> $preferredPosition */
                    $preferredPosition = is_array($rawPreferredPosition) ? $rawPreferredPosition : [];
                    $participant->preferredPosition = $preferredPosition;
                })(),
                'printedHandbook' => (function () use ($params, $participant): void {
                    $participant->printedHandbook = array_key_exists('printedHandbook', $params) ? true : null;
                })(),
                'patrolName' => (function () use ($params, $participant): void {
                    if ($participant instanceof PatrolLeader || $participant instanceof TroopLeader) {
                        $participant->patrolName = $params['patrolName'] ?? null;
                    }
                })(),
                'technicalTeamName' => (function () use ($params, $participant): void {
                    if ($participant instanceof TechnicalTeamLeader) {
                        $participant->technicalTeamName = $params['technicalTeamName'] ?? null;
                    }
                })(),
                'telephoneNumber' => (function () use ($params, $participant): void {
                    $participant->setTelephoneNumberNormalized($params['telephoneNumber'] ?? null);
                })(),
                default => (function () use ($slug, $params, $participant, $item): void {
                    $value = $params[$slug] ?? null;
                    // the "not assigned" option of an admin-only select posts '', stored as null to mean no value
                    if ($item->adminOnly && $item->type === ContentArbiterItemType::Select && $value === '') {
                        $value = null;
                    }
                    $participant->__set($slug, $value);
                })(),
            };
        }
    }

    public function isCloseRegistrationValid(Participant $participant): RegistrationCloseResult
    {
        $result = RegistrationCloseResult::startChecking();
        $event = $participant->getUserButNotNull()->event;

        if ($participant instanceof PatrolLeader) {
            $result = $this->validatePatrolLeaderRegistrationClose($participant, $event, $result);
        }

        if ($participant instanceof TroopLeader) {
            $result = $this->validateTroopLeaderRegistrationClose($participant, $event, $result);
        }

        if ($participant instanceof TechnicalTeamLeader) {
            $result = $this->validateTechnicalTeamLeaderRegistrationClose($participant, $event, $result);
        }

        $invalidItems = $this->getInvalidItemsForClose(
            $participant,
            $event->eventType->getContentArbiterForRole($participant->getRoleOrFail()),
        );
        if ($invalidItems !== []) {
            $fieldLabels = array_map(
                fn (ContentArbiterItem $item): string => $item->label,
                $invalidItems,
            );
            $result = $result->withWarning('flash.warning.noLockFields', ['%fields%' => $fieldLabels]);
        }

        if ($this->isParticipantOrEventFull($participant)) {
            $result = $result->withWarning('flash.warning.fullRegistration');
        }

        if (!$participant instanceof TroopParticipant && !$event->canRegistrationBeLocked()) {
            $result = $result->withWarning('flash.warning.registrationNotAllowed', [
                '%difference%' => $event->startRegistration->diff(DateTimeUtils::getDateTime())->format('%H:%I:%S'),
            ]);
        }

        if (
            $event->eventType->enforceActiveSkautisMembership()
            && $participant->getUserButNotNull()->loginType === UserLoginType::Skautis
            && $participant->getUserButNotNull()->skautisHasMembership !== true
        ) {
            $result = $result->withWarning('flash.warning.missingSkautisMembership');
        }

        return $result;
    }

    public function isParticipantOrEventFull(Participant $participant): bool
    {
        $event = $participant->getUserButNotNull()->event;

        if ($event->eventType->isFullForParticipant(
            $participant,
            $this->getClosedSameRoleParticipantsCountForCapacity($participant),
        )) {
            return true;
        }

        return $event->maximalClosedParticipantsCount !== null
            && $this->getParticipantsComingToEventCount($event) >= $event->maximalClosedParticipantsCount;
    }

    private function validateTechnicalTeamLeaderRegistrationClose(
        TechnicalTeamLeader $technicalTeamLeader,
        Event $event,
        RegistrationCloseResult $result,
    ): RegistrationCloseResult {
        $contentArbiter = $event->getEventType()->getContentArbiterTechnicalTeamParticipant();
        foreach ($technicalTeamLeader->technicalTeamParticipants as $participant) {
            if ($this->isParticipantDataValidForClose($participant, $contentArbiter) === false) {
                $result = $result->withWarning('flash.warning.ttlWrongDataParticipant', [
                    '%participantFullName%' => $participant->getFullName(),
                ]);
            }
        }

        return $result;
    }

    private function validatePatrolLeaderRegistrationClose(
        PatrolLeader $patrolLeader,
        Event $event,
        RegistrationCloseResult $result,
    ): RegistrationCloseResult {
        $participants = $patrolLeader->patrolParticipants;

        $participantsCount = count($participants);
        if ($participantsCount < $event->getMinimalPpCount($patrolLeader)) {
            $result = $result->withWarning('flash.warning.plTooFewParticipants', [
                '%minimalPatrolParticipantsCount%' => (string)$event->getMinimalPpCount($patrolLeader),
            ]);
        }
        $maximalPpCount = $event->getMaximalPpCount($patrolLeader);
        if ($maximalPpCount !== null && $participantsCount > $maximalPpCount) {
            $result = $result->withWarning('flash.warning.plTooManyParticipants', [
                '%maximalPatrolParticipantsCount%' => (string)$maximalPpCount,
            ]);
        }

        $contentArbiterPatrolParticipant = $event->getEventType()->getContentArbiterPatrolParticipant();
        foreach ($participants as $participant) {
            if (!$this->isParticipantDataValidForClose(
                $participant,
                $contentArbiterPatrolParticipant,
            )) {
                $result = $result->withWarning('flash.warning.plWrongDataParticipant', [
                    '%participantFullName%' => $participant->getFullName(),
                ]);
            }
        }

        return $result;
    }

    private function validateTroopLeaderRegistrationClose(
        TroopLeader $troopLeader,
        Event $event,
        RegistrationCloseResult $result,
    ): RegistrationCloseResult {
        $troopParticipants = $troopLeader->troopParticipants;

        $participantsCount = count($troopParticipants);
        if ($participantsCount < $event->getMinimalPpCount($troopLeader)) {
            $result = $result->withWarning('flash.warning.tlTooFewParticipantsTroop', [
                '%minimalTroopParticipantsCount%' => (string)$event->getMinimalPpCount($troopLeader),
            ]);
        }
        $maximalTpCount = $event->getMaximalPpCount($troopLeader);
        if ($maximalTpCount !== null && $participantsCount > $maximalTpCount) {
            $result = $result->withWarning('flash.warning.tlTooManyParticipantsTroop', [
                '%maximalTroopParticipantsCount%' => (string)$maximalTpCount,
            ]);
        }

        foreach ($troopParticipants as $participant) {
            if (!$this->isParticipantDataValidForClose(
                $participant,
                $event->getEventType()->getContentArbiterTroopParticipant(),
            )) {
                $result = $result->withWarning('flash.warning.tlWrongDataParticipant', [
                    '%participantFullName%' => $participant->getFullName(),
                ]);
            }

            if ($participant->getUserButNotNull()->status === UserStatus::Open) {
                $result = $result->withWarning('flash.warning.tpNotClosed', [
                    '%participantFullName%' => $participant->getFullName(),
                ]);
            }
        }

        return $result;
    }

    /**
     * @return list<ContentArbiterItem>
     */
    public function getInvalidItemsForClose(Participant $p, AbstractContentArbiter $ca): array
    {
        $age = $p->getAgeAtStartOfEvent();
        $invalid = [];

        foreach ($ca->getParticipantEditableItems() as $item) {
            if (!$item->required || !$item->appliesToAge($age)) {
                continue;
            }

            if ($item->type === ContentArbiterItemType::File) {
                if ($p->getUploadedFilename($item->slug) === null) {
                    $invalid[] = $item;
                }

                continue;
            }

            if ($item->type === ContentArbiterItemType::TshirtComposite) {
                if ($p->getTshirtShape() === null || $p->getTshirtSize() === null) {
                    $invalid[] = $item;
                }

                continue;
            }

            if (in_array($p->getValueForField($item->slug), [null, ''], true)) {
                $invalid[] = $item;
            }
        }

        if ($ca->email->allowed && $p->email !== null && filter_var($p->email, FILTER_VALIDATE_EMAIL) === false) {
            $invalid[] = $ca->email;
        }

        if (
            $ca->phone->allowed
            && $p->telephoneNumber !== null
            && preg_match('/^\+[0-9 ]+$/', Participant::normalizeTelephoneNumber($p->telephoneNumber)) === 0
        ) {
            $invalid[] = $ca->phone;
        }

        return $invalid;
    }

    public function isParticipantDataValidForClose(Participant $p, AbstractContentArbiter $ca): bool
    {
        return $this->getInvalidItemsForClose($p, $ca) === [];
    }

    private function getClosedSameRoleParticipantsCountForCapacity(Participant $participant): int
    {
        $event = $participant->getUserButNotNull()->event;

        return $this->participantRepository->getParticipantsCount(
            $participant->role === null ? [] : [$participant->role],
            [
                UserStatus::Closed,
                UserStatus::Approved,
                UserStatus::Paid,
            ],
            $event,
            $event->eventType->countContingentsTogetherForCapacity() === false,
            $participant->contingent,
        );
    }

    public function getParticipantsComingToEventCount(Event $event): int
    {
        $allParticipants = $this->participantRepository->getParticipantsCount(
            ParticipantRole::all(),
            [
                UserStatus::Closed,
                UserStatus::Approved,
                UserStatus::Paid,
            ],
            $event,
        );

        $untiedParticipants = $this->troopParticipantRepository->getUnopenedUntiedCount($event);

        return $allParticipants - $untiedParticipants;
    }

    public function closeRegistration(Participant $participant): RegistrationCloseResult
    {
        $user = $participant->getUserButNotNull();
        $result = RegistrationCloseResult::startChecking();
        $closedParticipant = $this->participantRepository->transactional(
            function () use ($participant, $user, &$result): ?Participant {
                $this->eventRepository->lockForCapacity($user->event);

                if ($this->userRepository->get($user->id)->status !== UserStatus::Open) {
                    return null;
                }

                $freshParticipant = $this->participantRepository->getOneBy(['id' => $participant->id]);
                $result = $this->isCloseRegistrationValid($freshParticipant);
                if ($result->isValid === false) {
                    return null;
                }

                $freshParticipant->registrationCloseDate = DateTimeUtils::getDateTime();
                $this->participantRepository->persist($freshParticipant);
                $this->userService->setUserClosed($user);

                return $freshParticipant;
            },
        );

        if ($closedParticipant !== null) {
            $this->mailer->sendRegistrationClosed($user, $closedParticipant);
            $this->metrics->count(
                MetricName::RegistrationsLocked,
                1,
                [
                    'role' => $closedParticipant->role->value ?? 'unknown',
                    'event' => $user->event->slug,
                ],
            );
        }

        return $result;
    }

    public function addNewPayment(Participant $participant, int $price, string $reason): Payment
    {
        $payment = $this->paymentService->createAndPersistNewCustomPayment($participant, $price, $reason);
        $this->userService->setUserApproved($participant->getUserButNotNull());
        $this->mailer->sendRegistrationApprovedWithNonFirstPayment($participant, $payment);

        return $payment;
    }

    public function cancelPayment(
        Payment $payment,
        string $reason,
        PaymentSource $source = PaymentSource::Unknown,
    ): Payment {
        $this->paymentService->cancelPayment($payment, $source);
        if ($payment->isForOrder()) {
            $this->orderService->notifyPaymentCancelled($payment, $reason);

            return $payment;
        }

        $participant = $payment->participant;
        $isRegistrationFinished = false;

        if ($this->paymentRepository->countWaitingPayments($participant) === 0) {
            if ($this->paymentRepository->countPaidPayments($participant) === 0) {
                $this->userService->setUserClosed($participant->getUserButNotNull());
            } elseif ($participant->registrationPayDate === null) {
                $this->paymentService->markParticipantPaid($participant, DateTimeUtils::getDateTime());
                $isRegistrationFinished = true;
            } else {
                $this->userService->setUserPaid($participant->getUserButNotNull());
                if ($participant instanceof TroopLeader) {
                    foreach ($participant->troopParticipants as $tp) {
                        $this->userService->setUserPaid($tp->getUserButNotNull());
                    }
                }
            }
        }

        $this->mailer->sendCancelledPayment($participant, $reason);
        if ($isRegistrationFinished) {
            $this->mailer->sendRegistrationPaid($participant);
        }

        return $payment;
    }

    /**
     * @throws RefusalException
     */
    public function assertPriceChangeable(Payment $payment): void
    {
        if ($payment->isForOrder()) {
            throw new RefusalException(PaymentRefusal::OrderPriceFixed);
        }

        if ($payment->status !== PaymentStatus::Waiting) {
            throw new RefusalException(PaymentRefusal::NotWaiting);
        }
    }

    public function changePaymentPrice(Payment $oldPayment, int $newPrice, string $reason): Payment
    {
        $this->assertPriceChangeable($oldPayment);

        $participant = $oldPayment->participant;

        $this->paymentService->cancelPayment($oldPayment, PaymentSource::ChangePrice);

        $newPayment = $this->paymentService->createAndPersistNewCustomPayment($participant, $newPrice, $reason);

        if ($newPrice === 0) {
            $this->paymentService->confirmPayment($newPayment, PaymentSource::ChangePrice);
        } else {
            $this->mailer->sendPaymentPriceChanged($participant, $newPayment, $reason);
        }

        $this->metrics->count(MetricName::PaymentsPriceChanged, 1);

        return $newPayment;
    }

    /**
     * @throws RefusalException
     */
    public function denyRegistration(Participant $participant, string $reason): Participant
    {
        $user = $participant->getUserButNotNull();
        if ($user->status !== UserStatus::Closed) {
            throw new RefusalException(ParticipantRefusal::NotWaitingForApproval);
        }

        $this->mailer->sendDeniedRegistration($participant, $reason);
        $this->userService->setUserOpen($user);
        $this->metrics->count(
            MetricName::RegistrationsDenied,
            1,
            [
                'role' => $participant->role->value ?? 'unknown',
                'event' => $user->event->slug,
            ],
        );

        return $participant;
    }

    /**
     * @throws RefusalException
     */
    public function returnToApproval(Participant $participant, string $reason): void
    {
        if ($participant->canReturnToApproval() === false) {
            throw new RefusalException(ParticipantRefusal::CannotReturnToApproval);
        }

        $this->userRepository->transactional(function () use ($participant, $reason): void {
            $user = $participant->getUserButNotNull();
            if ($this->userRepository->claimStatusChange($user, UserStatus::Approved, UserStatus::Closed) === false) {
                throw new RefusalException(ParticipantRefusal::CannotReturnToApproval);
            }

            if ($this->paymentRepository->countWaitingPayments($participant) > 0) {
                throw new RefusalException(ParticipantRefusal::CannotReturnToApproval);
            }

            $this->mailer->sendReturnedToApproval($participant, $reason);
        });
    }

    /**
     * @throws RefusalException
     */
    public function approveRegistration(Participant $participant): Participant
    {
        if ($participant->getUserButNotNull()->status === UserStatus::Approved) {
            throw new RefusalException(ParticipantRefusal::AlreadyApproved);
        }

        if ($participant->getUserButNotNull()->status !== UserStatus::Closed) {
            throw new RefusalException(ParticipantRefusal::NotWaitingForApproval);
        }

        if (
            $participant instanceof TroopLeader
            && $participant->getNotApprovedTroopParticipants() !== []
        ) {
            throw new RefusalException(ParticipantRefusal::TroopParticipantsNotApproved);
        }

        if ($participant instanceof TroopParticipant) {
            $this->setRegistrationApproved($participant);
            $this->mailer->sendTroopParticipantRegistrationFinished($participant);

            return $participant;
        }

        $price = $participant->getUserButNotNull()->event->getEventType()->getPrice($participant);
        $this->setRegistrationApproved($participant);

        if ($price === 0) {
            $this->userService->setUserPaid($participant->getUserButNotNull());
            $this->mailer->sendRegistrationApprovedNoPayment($participant);

            return $participant;
        }

        $payment = $this->paymentService->createAndPersistNewEventPayment($participant);
        $this->mailer->sendRegistrationApprovedWithPayment($participant, $payment);

        return $participant;
    }

    private function setRegistrationApproved(Participant $participant): void
    {
        $this->userService->setUserApproved($participant->getUserButNotNull());

        $participant->registrationApproveDate = DateTimeUtils::getDateTime();
        $this->participantRepository->persist($participant);
        $this->metrics->count(
            MetricName::RegistrationsApproved,
            1,
            [
                'role' => $participant->role->value ?? 'unknown',
                'event' => $participant->getUserButNotNull()->event->slug,
            ],
        );
    }

    /**
     * @throws RefusalException
     */
    public function cancelParticipant(Participant $participant): Participant
    {
        $refusal = $this->cancellationPolicy->findCancelRefusal($participant);
        if ($refusal !== null) {
            throw new RefusalException($refusal);
        }

        $releasedOrders = $this->participantRepository->transactional(
            function () use ($participant): array {
                $this->participantRepository->lock($participant);
                $this->userService->setUserCancelled($participant->getUserButNotNull());

                return $this->programmeEnrolmentService->freeAllProgrammes($participant);
            },
        );
        $this->orderService->notifyReleased($releasedOrders, OrderReleaseCause::RegistrationCancelled);

        return $participant;
    }

    /**
     * @throws RefusalException
     */
    public function uncancelParticipant(Participant $participant): Participant
    {
        $refusal = $this->cancellationPolicy->findUncancelRefusal($participant);
        if ($refusal !== null) {
            throw new RefusalException($refusal);
        }

        $this->userService->setUserPaid($participant->getUserButNotNull());

        return $participant;
    }

    /**
     * @param Participant[] $participants
     * TODO check if works correctly
     */
    public function generatePaymentsFor(array $participants): int
    {
        $count = 0;
        foreach ($participants as $participant) {
            $payment = $this->paymentService->createAndPersistNewEventPayment($participant);
            $this->userService->setUserApproved($participant->getUserButNotNull());
            $this->mailer->sendRegistrationApprovedWithNonFirstPayment($participant, $payment);
            $count++;
        }

        return $count;
    }

    public function setAsEntered(Participant $participant): Participant
    {
        $participant->entryDate = DateTimeUtils::getDateTime();
        $this->participantRepository->persist($participant);

        return $participant;
    }

    public function setAsUnentered(Participant $participant): Participant
    {
        $participant->entryDate = null;
        $this->participantRepository->persist($participant);

        return $participant;
    }

    public function setAsLeaved(Participant $participant): Participant
    {
        $participant->leaveDate = DateTimeUtils::getDateTime();
        $this->participantRepository->persist($participant);

        return $participant;
    }

    public function setAsUnleaved(Participant $participant): Participant
    {
        $participant->leaveDate = null;
        $this->participantRepository->persist($participant);

        return $participant;
    }

    public function tryChangeRole(string $roleFromBody, Participant $participant, Event $event): RoleChangeResult
    {
        $role = ParticipantRole::tryFrom($roleFromBody);
        if ($role === null || !in_array($role, $event->getAvailableRoles(), true)) {
            return RoleChangeResult::RoleNotValid;
        }

        if (
            $role->hasOwnUser() === false
            || $participant->hasOwnUser() === false
        ) {
            return RoleChangeResult::RoleNotValid;
        }

        $blocked = $this->findLeaderWithMembersBlock($participant);
        if ($blocked !== null) {
            return $blocked;
        }

        if ($role === $participant->role) {
            return RoleChangeResult::SameRole;
        }

        return $this->applyRoleChange($participant, $role);
    }

    public function tryChangeOwnRole(Participant $participant, string $roleFromBody): RoleChangeResult
    {
        $blocked = $this->findOwnRoleChangeBlock($participant);
        if ($blocked !== null) {
            return $blocked;
        }

        $role = $this->userService->findSelectableRole($participant->getUserButNotNull(), $roleFromBody);
        if ($role === null) {
            return RoleChangeResult::RoleNotValid;
        }

        return $this->applyRoleChange($participant, $role);
    }

    public function findOwnRoleChangeBlock(Participant $participant): ?RoleChangeResult
    {
        if ($participant instanceof TroopParticipant && $participant->troopLeader !== null) {
            return RoleChangeResult::TroopParticipantInTroop;
        }

        return $this->findLeaderWithMembersBlock($participant);
    }

    private function findLeaderWithMembersBlock(Participant $participant): ?RoleChangeResult
    {
        return match (true) {
            $participant instanceof TechnicalTeamLeader
                && $participant->getTechnicalTeamParticipantsCount() > 0
                => RoleChangeResult::TechnicalTeamHasParticipants,
            $participant instanceof PatrolLeader
                && $participant->getPatrolParticipantsCount() > 0 => RoleChangeResult::PatrolHasParticipants,
            $participant instanceof TroopLeader
                && $participant->getTroopParticipantsCount() > 0 => RoleChangeResult::TroopHasParticipants,
            default => null,
        };
    }

    private function applyRoleChange(Participant $participant, ParticipantRole $role): RoleChangeResult
    {
        $user = $participant->getUserButNotNull();

        return $this->participantRepository->transactional(
            function () use ($participant, $role, $user): RoleChangeResult {
                $this->eventRepository->lockForCapacity($user->event);

                if ($this->userRepository->get($user->id)->status !== UserStatus::Open) {
                    return RoleChangeResult::NotOpen;
                }

                if ($participant instanceof TroopParticipant) {
                    $participant->troopLeader = null;
                }
                if (in_array($role, [ParticipantRole::PatrolLeader, ParticipantRole::TroopLeader], true) === false) {
                    $participant->subcamp = null;
                }

                $participant->role = $role;
                $this->participantRepository->persist($participant);

                return RoleChangeResult::Success;
            },
        );
    }

    public function setAdminNote(Participant $participant, string $adminNote): Participant
    {
        $participant->adminNote = $adminNote;
        $this->participantRepository->persist($participant);

        return $participant;
    }

    public function getPatrolsRoster(Event $event): PatrolsRoster
    {
        /** @var array<PatrolLeader> $patrolLeaders */
        $patrolLeaders = $this->participantRepository->getAllParticipantsWithStatus(
            [ParticipantRole::PatrolLeader],
            [UserStatus::Paid],
            $event,
        );

        $singlePatrolsRoster = [];
        foreach ($patrolLeaders as $pl) {
            $singlePatrolsRoster[] = new SinglePatrolRoster(
                (string)$pl->id,
                $pl->patrolName ?? '',
                $pl->contingent ?? '',
                $pl->getFullName(),
                $this->tshirtService->displaySize($pl->getTshirtSize()),
                array_map(
                    fn (PatrolParticipant $pp): array => [
                        'name' => $pp->getFullName(),
                        'tshirtSize' => $this->tshirtService->displaySize($pp->getTshirtSize()),
                    ],
                    $pl->patrolParticipants,
                ),
            );
        }

        return new PatrolsRoster($singlePatrolsRoster);
    }
}
