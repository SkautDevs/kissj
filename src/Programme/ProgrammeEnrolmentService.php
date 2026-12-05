<?php

declare(strict_types=1);

namespace kissj\Programme;

use kissj\Application\DateTimeUtils;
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

    public function enrol(Participant $participant, int $programmeId): ProgrammeEnrolmentResult
    {
        $result = $this->programmeRepository->transactional(
            function () use ($participant, $programmeId): ProgrammeEnrolmentResult {
                $this->participantRepository->lock($participant);

                $refusal = $this->findSelfServiceRefusal(
                    $this->userRepository->get($participant->getUserButNotNull()->id),
                );
                if ($refusal !== null) {
                    return $refusal;
                }

                $programme = $this->programmeRepository->findWithLock($programmeId);

                if (
                    $programme === null
                    || $programme->event->id !== $participant->getUserButNotNull()->event->id
                ) {
                    return ProgrammeEnrolmentResult::failure(ProgrammeEnrolmentError::NotFound);
                }

                if ($programme->isAutoenrolled) {
                    return ProgrammeEnrolmentResult::failure(ProgrammeEnrolmentError::NotPossible);
                }

                if ($programme->isForRole($participant->getRoleOrFail()) === false) {
                    return ProgrammeEnrolmentResult::failure(ProgrammeEnrolmentError::WrongRole);
                }

                if ($programme->isForSubcamp($participant->getGroupSubcamp()) === false) {
                    return ProgrammeEnrolmentResult::failure(ProgrammeEnrolmentError::WrongSubcamp);
                }

                if ($this->programmeEnrolmentRepository->findActive($programme, $participant) !== null) {
                    return ProgrammeEnrolmentResult::failure(ProgrammeEnrolmentError::AlreadyEnrolled);
                }

                foreach ($this->programmeEnrolmentRepository->findActiveForParticipant($participant) as $existing) {
                    if ($programme->isExclusiveWith($existing->programme)) {
                        return ProgrammeEnrolmentResult::failure(ProgrammeEnrolmentError::Conflict);
                    }
                }

                $taken = $this->programmeEnrolmentRepository->countActiveForProgramme($programme);
                if ($taken >= $programme->capacity) {
                    return ProgrammeEnrolmentResult::failure(ProgrammeEnrolmentError::Full);
                }

                $this->programmeEnrolmentRepository->create($programme, $participant);

                return ProgrammeEnrolmentResult::success();
            },
        );

        $this->countOutcome($participant, $result, MetricName::ProgrammesEnrolled);
        if ($result->error === null) {
            $this->logger->info(
                'Enrolled participant in programme',
                ['programmeId' => $programmeId, 'participantId' => $participant->id],
            );
        }

        return $result;
    }

    public function withdraw(Participant $participant, int $programmeId): ProgrammeEnrolmentResult
    {
        $refusal = $this->findSelfServiceRefusal($participant->getUserButNotNull());
        if ($refusal !== null) {
            $this->countOutcome($participant, $refusal, MetricName::ProgrammesWithdrawn);

            return $refusal;
        }

        $result = $this->programmeRepository->transactional(
            function () use ($participant, $programmeId): ProgrammeEnrolmentResult {
                $programme = $this->programmeRepository->findWithLock($programmeId);

                if (
                    $programme === null
                    || $programme->event->id !== $participant->getUserButNotNull()->event->id
                ) {
                    return ProgrammeEnrolmentResult::failure(ProgrammeEnrolmentError::NotFound);
                }

                if ($programme->isAutoenrolled) {
                    return ProgrammeEnrolmentResult::failure(ProgrammeEnrolmentError::NotPossible);
                }

                $enrolment = $this->programmeEnrolmentRepository->findActive($programme, $participant);
                if ($enrolment === null) {
                    return ProgrammeEnrolmentResult::failure(ProgrammeEnrolmentError::NotEnrolled);
                }

                $this->programmeEnrolmentRepository->softDelete($enrolment, DateTimeUtils::getDateTime());

                return ProgrammeEnrolmentResult::success();
            },
        );

        $this->countOutcome($participant, $result, MetricName::ProgrammesWithdrawn);
        if ($result->error === null) {
            $this->logger->info(
                'Withdrew participant from programme',
                ['programmeId' => $programmeId, 'participantId' => $participant->id],
            );
        }

        return $result;
    }

    public function adminAssign(Programme $programme, Participant $participant): ProgrammeEnrolmentResult
    {
        if ($programme->isAutoenrolled) {
            return ProgrammeEnrolmentResult::failure(ProgrammeEnrolmentError::AutoenrolledNoAssign);
        }

        $result = $this->programmeRepository->transactional(
            function () use ($programme, $participant): ProgrammeEnrolmentResult {
                $this->participantRepository->lock($participant);

                $user = $this->userRepository->get($participant->getUserButNotNull()->id);
                if ($user->status === UserStatus::Cancelled) {
                    return ProgrammeEnrolmentResult::failure(ProgrammeEnrolmentError::CancelledNoAssign);
                }

                if ($this->programmeRepository->findWithLock($programme->id) === null) {
                    return ProgrammeEnrolmentResult::failure(ProgrammeEnrolmentError::NotFound);
                }

                if ($this->programmeEnrolmentRepository->findActive($programme, $participant) !== null) {
                    return ProgrammeEnrolmentResult::failure(ProgrammeEnrolmentError::AlreadyAssigned);
                }

                $this->programmeEnrolmentRepository->create($programme, $participant);

                return ProgrammeEnrolmentResult::success('flash.success.programmeParticipantAssigned');
            },
        );

        if ($result->error === null) {
            $this->logger->info(
                'Assigned participant to programme',
                ['programmeId' => $programme->id, 'participantId' => $participant->id],
            );
        }

        return $result;
    }

    public function adminRemove(Programme $programme, Participant $participant): ProgrammeEnrolmentResult
    {
        $result = $this->programmeRepository->transactional(
            function () use ($programme, $participant): ProgrammeEnrolmentResult {
                $this->programmeRepository->findWithLock($programme->id);
                $enrolment = $this->programmeEnrolmentRepository->findActive($programme, $participant);
                if ($enrolment === null) {
                    return ProgrammeEnrolmentResult::failure(ProgrammeEnrolmentError::NotAssigned);
                }

                $this->programmeEnrolmentRepository->softDelete($enrolment, DateTimeUtils::getDateTime());

                return ProgrammeEnrolmentResult::success('flash.success.programmeParticipantRemoved');
            },
        );

        if ($result->error === null) {
            $this->logger->info(
                'Removed participant from programme',
                ['programmeId' => $programme->id, 'participantId' => $participant->id],
            );
        }

        return $result;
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

    private function findSelfServiceRefusal(User $user): ?ProgrammeEnrolmentResult
    {
        if ($user->status !== UserStatus::Paid) {
            return ProgrammeEnrolmentResult::failure(ProgrammeEnrolmentError::NotPaid);
        }

        if ($user->event->isProgrammeEnrolmentOpen() === false) {
            return ProgrammeEnrolmentResult::failure(ProgrammeEnrolmentError::Closed);
        }

        return null;
    }

    private function countOutcome(
        Participant $participant,
        ProgrammeEnrolmentResult $result,
        MetricName $successMetric,
    ): void {
        $attributes = ['event' => $participant->getUserButNotNull()->event->slug];

        if ($result->error === null) {
            $this->metrics->count($successMetric, 1, $attributes);

            return;
        }

        $this->metrics->count(
            MetricName::ProgrammesEnrolmentRefused,
            1,
            [...$attributes, 'error' => $result->error->value, 'action' => $successMetric->value],
        );
    }
}
