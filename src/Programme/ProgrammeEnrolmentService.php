<?php

declare(strict_types=1);

namespace kissj\Programme;

use DateTimeInterface;
use kissj\Application\DateTimeUtils;
use kissj\Authorization\RefusalException;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use kissj\Telemetry\MetricName;
use kissj\Telemetry\Metrics;
use kissj\User\User;
use kissj\User\UserRepository;
use kissj\User\UserStatus;
use Psr\Log\LoggerInterface;

readonly class ProgrammeEnrolmentService
{
    public function __construct(
        private ProgrammeRepository $programmeRepository,
        private ProgrammeEnrolmentRepository $programmeEnrolmentRepository,
        private ParticipantRepository $participantRepository,
        private UserRepository $userRepository,
        private Metrics $metrics,
        private LoggerInterface $logger,
    ) {
    }

    public function enrol(Participant $participant, int $programmeId): void
    {
        $refusal = $this->programmeRepository->transactional(
            function () use ($participant, $programmeId): ?ProgrammeEnrolmentRefusal {
                $this->participantRepository->lock($participant);

                $refusal = $this->findSelfServiceRefusal(
                    $this->userRepository->get($participant->getUserButNotNull()->id),
                );
                if ($refusal !== null) {
                    return $refusal;
                }

                $programme = $this->findChangeable(
                    $this->programmeRepository->findWithLock($programmeId),
                    $participant,
                    DateTimeUtils::getDateTime(),
                );
                if ($programme instanceof ProgrammeEnrolmentRefusal) {
                    return $programme;
                }

                $refusal = $this->findOfferRefusal($programme, $participant)
                    ?? $this->findPlaceRefusal($programme, $participant, []);
                if ($refusal !== null) {
                    return $refusal;
                }

                $this->programmeEnrolmentRepository->create($programme, $participant);

                return null;
            },
        );

        $this->countOutcome($participant, $refusal, MetricName::ProgrammesEnrolled);
        if ($refusal !== null) {
            throw new RefusalException($refusal);
        }

        $this->logger->info(
            'Enrolled participant in programme',
            ['programmeId' => $programmeId, 'participantId' => $participant->id],
        );
    }

    public function withdraw(Participant $participant, int $programmeId): void
    {
        $refusal = $this->findSelfServiceRefusal($participant->getUserButNotNull());
        if ($refusal !== null) {
            $this->countOutcome($participant, $refusal, MetricName::ProgrammesWithdrawn);

            throw new RefusalException($refusal);
        }

        $refusal = $this->programmeRepository->transactional(
            function () use ($participant, $programmeId): ?ProgrammeEnrolmentRefusal {
                $programme = $this->findChangeable(
                    $this->programmeRepository->findWithLock($programmeId),
                    $participant,
                    DateTimeUtils::getDateTime(),
                );
                if ($programme instanceof ProgrammeEnrolmentRefusal) {
                    return $programme;
                }

                $enrolment = $this->programmeEnrolmentRepository->findActive($programme, $participant);
                if ($enrolment === null) {
                    return ProgrammeEnrolmentRefusal::NotEnrolled;
                }

                $this->programmeEnrolmentRepository->softDelete($enrolment, DateTimeUtils::getDateTime());

                return null;
            },
        );

        $this->countOutcome($participant, $refusal, MetricName::ProgrammesWithdrawn);
        if ($refusal !== null) {
            throw new RefusalException($refusal);
        }

        $this->logger->info(
            'Withdrew participant from programme',
            ['programmeId' => $programmeId, 'participantId' => $participant->id],
        );
    }

    /**
     * @param list<int> $withdrawFromIds
     */
    public function swap(Participant $participant, int $programmeId, array $withdrawFromIds): void
    {
        $refusal = $this->programmeRepository->transactional(
            function () use ($participant, $programmeId, $withdrawFromIds): ?ProgrammeEnrolmentRefusal {
                $this->participantRepository->lock($participant);

                $refusal = $this->findSelfServiceRefusal(
                    $this->userRepository->get($participant->getUserButNotNull()->id),
                );
                if ($refusal !== null) {
                    return $refusal;
                }

                $programmes = $this->lockProgrammes([$programmeId, ...$withdrawFromIds]);
                $now = DateTimeUtils::getDateTime();

                $target = $this->findChangeable($programmes[$programmeId], $participant, $now);
                if ($target instanceof ProgrammeEnrolmentRefusal) {
                    return $target;
                }

                $refusal = $this->findOfferRefusal($target, $participant);
                if ($refusal !== null) {
                    return $refusal;
                }

                $enrolments = [];
                foreach ($withdrawFromIds as $withdrawFromId) {
                    $listed = $this->findChangeable($programmes[$withdrawFromId], $participant, $now);
                    if ($listed instanceof ProgrammeEnrolmentRefusal) {
                        return $listed;
                    }

                    $enrolment = $this->programmeEnrolmentRepository->findActive($listed, $participant);
                    if ($enrolment === null) {
                        return ProgrammeEnrolmentRefusal::NotEnrolled;
                    }

                    $enrolments[] = $enrolment;
                }

                $refusal = $this->findPlaceRefusal($target, $participant, $withdrawFromIds);
                if ($refusal !== null) {
                    return $refusal;
                }

                foreach ($enrolments as $enrolment) {
                    $this->programmeEnrolmentRepository->softDelete($enrolment, $now);
                }
                $this->programmeEnrolmentRepository->create($target, $participant);

                return null;
            },
        );

        $this->countOutcome($participant, $refusal, MetricName::ProgrammesSwapped);
        if ($refusal !== null) {
            throw new RefusalException($refusal);
        }

        $this->logger->info(
            'Swapped programmes of participant',
            [
                'programmeId' => $programmeId,
                'withdrawFromIds' => $withdrawFromIds,
                'participantId' => $participant->id,
            ],
        );
    }

    public function adminAssign(Programme $programme, Participant $participant): void
    {
        $refusal = $this->programmeRepository->transactional(
            function () use ($programme, $participant): ?ProgrammeEnrolmentRefusal {
                $this->participantRepository->lock($participant);

                $user = $this->userRepository->get($participant->getUserButNotNull()->id);
                if ($user->status === UserStatus::Cancelled) {
                    return ProgrammeEnrolmentRefusal::CancelledNoAssign;
                }

                $lockedProgramme = $this->programmeRepository->findWithLock($programme->id);
                if ($lockedProgramme === null) {
                    return ProgrammeEnrolmentRefusal::NotFound;
                }

                // the given entity can be older than another admin's change
                if ($lockedProgramme->isAutoenrolled) {
                    return ProgrammeEnrolmentRefusal::AutoenrolledNoAssign;
                }

                if ($this->programmeEnrolmentRepository->findActive($lockedProgramme, $participant) !== null) {
                    return ProgrammeEnrolmentRefusal::AlreadyAssigned;
                }

                $this->programmeEnrolmentRepository->create($lockedProgramme, $participant);

                return null;
            },
        );

        if ($refusal !== null) {
            throw new RefusalException($refusal);
        }

        $this->logger->info(
            'Assigned participant to programme',
            ['programmeId' => $programme->id, 'participantId' => $participant->id],
        );
    }

    public function adminRemove(Programme $programme, Participant $participant): void
    {
        $refusal = $this->programmeRepository->transactional(
            function () use ($programme, $participant): ?ProgrammeEnrolmentRefusal {
                $this->programmeRepository->findWithLock($programme->id);
                $enrolment = $this->programmeEnrolmentRepository->findActive($programme, $participant);
                if ($enrolment === null) {
                    return ProgrammeEnrolmentRefusal::NotAssigned;
                }

                $this->programmeEnrolmentRepository->softDelete($enrolment, DateTimeUtils::getDateTime());

                return null;
            },
        );

        if ($refusal !== null) {
            throw new RefusalException($refusal);
        }

        $this->logger->info(
            'Removed participant from programme',
            ['programmeId' => $programme->id, 'participantId' => $participant->id],
        );
    }

    public function freeAllProgrammes(Participant $participant): void
    {
        $enrolmentCount = $this->programmeEnrolmentRepository->softDeleteAllActiveForParticipant(
            $participant,
            DateTimeUtils::getDateTime(),
        );
        if ($enrolmentCount > 0) {
            $this->logger->info(
                'Freed programme enrolments of participant',
                ['participantId' => $participant->id, 'enrolmentCount' => $enrolmentCount],
            );
        }
    }

    /**
     * @return list<ProgrammeEnrolment>
     */
    public function getDashboardEnrolments(Participant $participant): array
    {
        if ($participant->getUserButNotNull()->status !== UserStatus::Paid) {
            return [];
        }

        return $this->programmeEnrolmentRepository->findActiveForParticipant($participant);
    }

    /**
     * @return list<Programme>
     */
    public function getDashboardAutoenrolledProgrammes(Participant $participant): array
    {
        $user = $participant->getUserButNotNull();
        if ($user->status === UserStatus::Cancelled) {
            return [];
        }

        return $this->programmeRepository->findActiveAutoenrolledFor(
            $user->event,
            $participant->getRoleOrFail(),
            $participant->getGroupSubcamp(),
        );
    }

    public function isSelfEnrolmentOpenFor(Participant $participant): bool
    {
        return $this->findSelfServiceRefusal($participant->getUserButNotNull()) === null;
    }

    private function findSelfServiceRefusal(User $user): ?ProgrammeEnrolmentRefusal
    {
        if ($user->status !== UserStatus::Paid) {
            return ProgrammeEnrolmentRefusal::NotPaid;
        }

        if ($user->event->isProgrammeEnrolmentOpen() === false) {
            return ProgrammeEnrolmentRefusal::Closed;
        }

        return null;
    }

    /**
     * Ascending ids, so that two swaps over the same programmes cannot deadlock.
     *
     * @param list<int> $programmeIds
     * @return array<int, Programme|null>
     */
    private function lockProgrammes(array $programmeIds): array
    {
        $ids = array_unique($programmeIds);
        sort($ids);

        $programmes = [];
        foreach ($ids as $id) {
            $programmes[$id] = $this->programmeRepository->findWithLock($id);
        }

        return $programmes;
    }

    private function findChangeable(
        ?Programme $programme,
        Participant $participant,
        DateTimeInterface $now,
    ): Programme|ProgrammeEnrolmentRefusal {
        if (
            $programme === null
            || $programme->event->id !== $participant->getUserButNotNull()->event->id
        ) {
            return ProgrammeEnrolmentRefusal::NotFound;
        }

        if ($programme->isAutoenrolled) {
            return ProgrammeEnrolmentRefusal::NotPossible;
        }

        if ($programme->hasStarted($now)) {
            return ProgrammeEnrolmentRefusal::Started;
        }

        return $programme;
    }

    private function findOfferRefusal(Programme $programme, Participant $participant): ?ProgrammeEnrolmentRefusal
    {
        if ($programme->isForRole($participant->getRoleOrFail()) === false) {
            return ProgrammeEnrolmentRefusal::WrongRole;
        }

        if ($programme->isForSubcamp($participant->getGroupSubcamp()) === false) {
            return ProgrammeEnrolmentRefusal::WrongSubcamp;
        }

        if ($this->programmeEnrolmentRepository->findActive($programme, $participant) !== null) {
            return ProgrammeEnrolmentRefusal::AlreadyEnrolled;
        }

        return null;
    }

    /**
     * @param list<int> $leavingIds programmes the participant leaves in the same step
     */
    private function findPlaceRefusal(
        Programme $programme,
        Participant $participant,
        array $leavingIds,
    ): ?ProgrammeEnrolmentRefusal {
        foreach ($this->programmeEnrolmentRepository->findActiveForParticipant($participant) as $existing) {
            if (
                in_array($existing->programme->id, $leavingIds, true) === false
                && $programme->isExclusiveWith($existing->programme)
            ) {
                return ProgrammeEnrolmentRefusal::Conflict;
            }
        }

        $taken = $this->programmeEnrolmentRepository->countActiveForProgramme($programme);
        if ($taken >= $programme->capacity) {
            return ProgrammeEnrolmentRefusal::Full;
        }

        return null;
    }

    private function countOutcome(
        Participant $participant,
        ?ProgrammeEnrolmentRefusal $refusal,
        MetricName $successMetric,
    ): void {
        $attributes = ['event' => $participant->getUserButNotNull()->event->slug];

        if ($refusal === null) {
            $this->metrics->count($successMetric, 1, $attributes);

            return;
        }

        $this->metrics->count(
            MetricName::ProgrammesEnrolmentRefused,
            1,
            [...$attributes, 'error' => $refusal->value, 'action' => $successMetric->value],
        );
    }
}
