<?php

declare(strict_types=1);

namespace kissj\Export;

use kissj\Event\Event;
use kissj\Orm\Order;
use kissj\Participant\Guest\Guest;
use kissj\Participant\Ist\Ist;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantRole;
use kissj\Participant\Patrol\PatrolLeader;
use kissj\Participant\Patrol\PatrolParticipant;
use kissj\Participant\TechnicalTeam\TechnicalTeamLeader;
use kissj\Participant\TechnicalTeam\TechnicalTeamParticipant;
use kissj\Participant\Troop\TroopLeader;
use kissj\Participant\Troop\TroopParticipant;
use kissj\Programme\Import\ProgrammeListRow;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeEnrolmentRepository;
use kissj\Programme\ProgrammeRepository;
use kissj\User\User;
use kissj\User\UserStatus;
use Symfony\Contracts\Translation\TranslatorInterface;

readonly class ExportService
{
    public function __construct(
        private ParticipantRepository $participantRepository,
        private ProgrammeRepository $programmeRepository,
        private ProgrammeEnrolmentRepository $programmeEnrolmentRepository,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @return non-empty-list<array<int, string>>
     */
    public function healthDataToCSV(Event $event, User $adminUser): array
    {
        $participants = $this->participantRepository->getAllParticipantsWithStatus(
            ParticipantRole::all(),
            [UserStatus::Paid],
            $event,
            $adminUser,
            sortedByTroopOrPatrol: true,
        );

        $rows = [];
        $rows[] = [
            'id', // 0
            'role',
            'status',
            'contingent',
            'name',
            'surname', // 5
            'gender',
            'health informations',
            'medicaments',
            'psychical health',
            'swimming', // 10
            'note',
        ];

        foreach ($participants as $participant) {
            $rows[] = [
                (string)$participant->id, // 0
                $participant->role->value ?? '',
                $participant->user?->status->value ?? '',
                $this->getContingentTranslated($participant),
                $participant->firstName ?? '',
                $participant->lastName ?? '', // 5
                $participant->gender ?? '',
                $participant->healthProblems ?? '',
                $participant->medicaments ?? '',
                $participant->psychicalHealthProblems ?? '',
                $participant->swimming ?? '', // 10
                $participant->notes ?? '',
            ];
        }

        return $rows;
    }

    /**
     * @return non-empty-list<array<int, string>>
     */
    public function paidContactDataToCSV(Event $event, User $adminUser): array
    {
        $participants = $this->participantRepository->getAllParticipantsWithStatus(
            ParticipantRole::all(),
            [UserStatus::Paid],
            $event,
            $adminUser,
            [new Order(Order::COLUMN_UPDATED_AT)],
        );

        $rows = [];
        $rows[] = [
            'id', // 0
            'role',
            'patrol participants',
            'contingent',
            'nickname',
            'first name', // 5
            'surname',
            'registration email',
            'contact email',
        ];

        foreach ($participants as $participant) {
            if ($participant->hasOwnUser()) {
                $rows[] = [
                    (string)$participant->id, // 0
                    $participant->role->value ?? '',
                    match (true) {
                        $participant instanceof PatrolLeader => (string)$participant->getPatrolParticipantsCount(),
                        $participant instanceof TroopLeader => (string)$participant->getTroopParticipantsCount(),
                        $participant instanceof TechnicalTeamLeader
                            => (string)$participant->getTechnicalTeamParticipantsCount(),
                        default => '',
                    },
                    $this->getContingentTranslated($participant),
                    $participant->nickname ?? '',
                    $participant->firstName ?? '', // 5
                    $participant->lastName ?? '',
                    $participant->user?->email ?? '',
                    $participant->email ?? '',
                ];
            }
        }

        return $rows;
    }

    /**
     * @return non-empty-list<array<string>>
     */
    public function allRegistrationDataToCSV(Event $event, User $adminUser): array
    {
        $participants = $this->participantRepository->getAllParticipantsWithStatus(
            ParticipantRole::all(),
            [UserStatus::Closed, UserStatus::Approved, UserStatus::Paid, UserStatus::Cancelled],
            $event,
            $adminUser,
            sortedByTroopOrPatrol: true,
        );

        $rows = [[
            'id', // 0
            'eventName',
            'role',
            'status',
            'contingent',
            'firstName', // 5
            'lastName',
            'nickname',
            'permanentResidence',
            'telephoneNumber',
            'gender', // 10
            'country',
            'email_user',
            'email_custom',
            'scoutUnit',
            'languages', // 15
            'birthDate',
            'age',
            'birthPlace',
            'healthProblems',
            'medicaments', // 20
            'psychicalHealthProblems',
            'foodPreferences',
            'foodPreferencesRaw',
            'idNumber',
            'scarf', // 25
            'swimming',
            'tshirt',
            'arrivalDate',
            'departureDate',
            'uploadedParentalConsentOriginalFilename', // 30
            'uploadedHospitalConsentOriginalFilename',
            'uploadedChildWorkCertOriginalFilename',
            'uploadedAdultEventCertOriginalFilename',
            'printedHandbook',
            'emergencyContact', // 35
            'notes',
            'updatedAt',
            'registrationCloseDate',
            'registrationApproveDate',
            'registrationPayDate', // 40
            'entryDate',
            'leaveDate',
            'patrolOrTroopLeaderId',
            'patrolName',
            'patrolParticipantCount', // 45
            'istSkills',
            'istPreferredPosition',
            'driverLicense',
            'tieCode',
            'deals', // 50
        ]];

        foreach ($participants as $participant) {
            $ptPart = match (true) {
                $participant instanceof PatrolLeader => [
                    (string)$participant->id,
                    $participant->patrolName ?? '',
                    (string)$participant->getPatrolParticipantsCount(),
                ],
                $participant instanceof TroopLeader => [
                    (string)$participant->id,
                    $participant->patrolName ?? '',
                    (string)$participant->getTroopParticipantsCount(),
                ],
                $participant instanceof PatrolParticipant => [
                    (string)$participant->patrolLeader->id,
                    $participant->patrolLeader->patrolName ?? '',
                    '',
                ],
                $participant instanceof TechnicalTeamLeader => [
                    (string)$participant->id,
                    $participant->technicalTeamName ?? '',
                    (string)$participant->getTechnicalTeamParticipantsCount(),
                ],
                $participant instanceof TechnicalTeamParticipant => [
                    (string)$participant->technicalTeamLeader->id,
                    $participant->technicalTeamLeader->technicalTeamName ?? '',
                    '',
                ],
                $participant instanceof TroopParticipant => [
                    (string)$participant->troopLeader?->id,
                    $participant->troopLeader->patrolName ?? '',
                    '',
                ],
                default => [
                    '',
                    '',
                    '',
                ],
            };

            if ($participant instanceof Ist || $participant instanceof Guest) {
                $istPart = [
                    $participant->skills ?? '',
                    $this->getPreferredPositionTranslated($participant),
                    $participant->driversLicense ?? '',
                ];
            } else {
                $istPart = [
                    '',
                    '',
                    '',
                ];
            }

            $rows[] = array_merge(
                [
                    (string)$participant->id, // 0
                    $participant->user?->event->readableName ?? '',
                    $participant->role->value ?? '',
                    $participant->user?->status->value ?? '',
                    $this->getContingentTranslated($participant),
                    $participant->firstName ?? '', // 5
                    $participant->lastName ?? '',
                    $participant->nickname ?? '',
                    $participant->permanentResidence ?? '',
                    $participant->telephoneNumber ?? '',
                    $participant->gender ?? '', // 10
                    $participant->country ?? '',
                    $participant->getUserButNotNull()->email,
                    $participant->email ?? '',
                    $participant->scoutUnit ?? '',
                    $participant->languages ?? '', // 15
                    $participant->birthDate !== null ? $participant->birthDate->format('d. m. Y') : '',
                    $participant->birthDate !== null ? (string)$participant->getAgeAtStartOfEvent() : '',
                    $participant->birthPlace ?? '',
                    $participant->healthProblems ?? '',
                    $participant->medicaments ?? '', // 20
                    $participant->psychicalHealthProblems ?? '',
                    $this->translator->trans($participant->foodPreferences ?? ''),
                    $participant->foodPreferences ?? '',
                    $participant->idNumber ?? '',
                    $participant->scarf ?? '', // 25
                    $this->translator->trans($participant->swimming ?? ''),
                    $this->translator->trans($participant->getTshirtSize() ?? '')
                        . ' - ' . $this->translator->trans($participant->getTshirtShape() ?? ''),
                    $participant->arrivalDate !== null ? $participant->arrivalDate->format('d. m. Y') : '',
                    $participant->departureDate !== null ? $participant->departureDate->format('d. m. Y') : '',
                    $participant->uploadedParentalConsentOriginalFilename ?? '', // 30
                    $participant->uploadedHospitalConsentOriginalFilename ?? '',
                    $participant->uploadedChildWorkCertOriginalFilename ?? '',
                    $participant->uploadedAdultEventCertOriginalFilename ?? '',
                    $participant->printedHandbook !== null ? (string)$participant->printedHandbook : '',
                    $participant->emergencyContact ?? '', // 35
                    $participant->notes ?? '',
                    $participant->updatedAt?->format('d. m. Y H:i:s') ?? '',
                    $participant->registrationCloseDate?->format('d. m. Y H:i:s') ?? '',
                    $participant->registrationApproveDate?->format('d. m. Y H:i:s') ?? '',
                    $participant->registrationPayDate?->format('d. m. Y H:i:s') ?? '', // 40
                    $participant->entryDate?->format('d. m. Y H:i:s') ?? '',
                    $participant->leaveDate?->format('d. m. Y H:i:s') ?? '',
                ],
                $ptPart,
                $istPart,
                [
                    $participant->tieCode,
                    $this->formatDeals($participant),
                ],
            );
        }

        return $rows;
    }

    /**
     * @return list<array<string>>
     */
    public function programmeEnrolmentsToCSV(Event $event, User $user): array
    {
        $canSeeEmail = $user->isTopAdmin();
        $rows = [array_merge(
            ['programme', 'section', 'start', 'end', 'place', 'participant'],
            $canSeeEmail ? ['email'] : [],
            ['role', 'enrolled at'],
        )];

        $enrolmentsByProgramme = $this->programmeEnrolmentRepository
            ->findActiveForEventGroupedByProgramme($event);
        foreach ($this->programmeRepository->findActiveForEvent($event) as $programme) {
            if ($programme->isAutoenrolled) {
                continue;
            }
            foreach ($enrolmentsByProgramme[$programme->id] ?? [] as $enrolment) {
                $participant = $enrolment->participant;
                $rows[] = array_merge(
                    [
                        $programme->name,
                        $programme->section->getLabel(),
                        $programme->start->format('Y-m-d H:i'),
                        $programme->end->format('Y-m-d H:i'),
                        $programme->getPlaceName(),
                        $participant->getFullName(),
                    ],
                    $canSeeEmail ? [$participant->getUserButNotNull()->email] : [],
                    [
                        $participant->getRoleOrFail()->value,
                        $enrolment->createdAt?->format('Y-m-d H:i') ?? '',
                    ],
                );
            }
        }

        return $rows;
    }

    /**
     * @return list<list<string>>
     */
    public function programmeListToCSV(Event $event): array
    {
        return array_merge(
            [ProgrammeListRow::HEADER],
            array_map(
                static fn (Programme $programme): array => ProgrammeListRow::fromProgramme($programme)->toCells(),
                $this->programmeRepository->findActiveForEvent($event),
            ),
        );
    }

    public function getContingentTranslated(Participant $participant): string
    {
        return $this->translator->trans($participant->getOwnOrLeaderContingent() ?? '');
    }

    public function getPreferredPositionTranslated(Ist|Guest $participant): string
    {
        $translated = [];
        /** @var list<string> $preferredPositions */
        $preferredPositions = $participant->preferredPosition ?? [];
        foreach ($preferredPositions as $position) {
            $translated[] = $this->translator->trans($position);
        }

        return implode(' | ', $translated);
    }

    public function formatDeals(Participant $participant): string
    {
        $parts = [];
        foreach ($participant->deals as $deal) {
            if ($deal->isDone) {
                $date = $deal->doneAt?->format('Y-m-d') ?? '';
                $part = sprintf('%s=done@%s', $deal->slug, $date);
                if ($deal->data !== '') {
                    $part .= ' ' . $deal->data;
                }
            } else {
                $part = sprintf('%s=pending', $deal->slug);
            }
            $parts[] = $part;
        }

        return implode(' | ', $parts);
    }
}
