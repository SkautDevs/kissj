<?php

declare(strict_types=1);

namespace kissj\Export;

use kissj\Deal\Deal;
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
            'subcamp',
            'name', // 5
            'surname',
            'gender',
            'health informations',
            'medicaments',
            'psychical health', // 10
            'swimming',
            'note',
        ];

        $subcampLabels = $this->getTranslatedSubcampLabels($event);
        foreach ($participants as $participant) {
            $rows[] = [
                (string)$participant->id, // 0
                $participant->role->value ?? '',
                $participant->user?->status->value ?? '',
                $this->getContingentTranslated($participant),
                $subcampLabels[$participant->getGroupSubcamp() ?? ''] ?? '',
                $participant->firstName ?? '', // 5
                $participant->lastName ?? '',
                $participant->gender ?? '',
                $participant->healthProblems ?? '',
                $participant->medicaments ?? '',
                $participant->psychicalHealthProblems ?? '', // 10
                $participant->swimming ?? '',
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
            'subcamp',
            'nickname', // 5
            'first name',
            'surname',
            'registration email',
            'contact email',
        ];

        $subcampLabels = $this->getTranslatedSubcampLabels($event);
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
                    $subcampLabels[$participant->getGroupSubcamp() ?? ''] ?? '',
                    $participant->nickname ?? '', // 5
                    $participant->firstName ?? '',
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
            'subcamp', // 5
            'firstName',
            'lastName',
            'nickname',
            'permanentResidence',
            'telephoneNumber', // 10
            'gender',
            'country',
            'email_user',
            'email_custom',
            'scoutUnit', // 15
            'languages',
            'birthDate',
            'age',
            'birthPlace',
            'healthProblems', // 20
            'medicaments',
            'psychicalHealthProblems',
            'foodPreferences',
            'foodPreferencesRaw',
            'idNumber', // 25
            'scarf',
            'swimming',
            'tshirt',
            'arrivalDate',
            'departureDate', // 30
            'uploadedParentalConsentOriginalFilename',
            'uploadedHospitalConsentOriginalFilename',
            'uploadedChildWorkCertOriginalFilename',
            'uploadedAdultEventCertOriginalFilename',
            'printedHandbook', // 35
            'emergencyContact',
            'notes',
            'updatedAt',
            'registrationCloseDate',
            'registrationApproveDate', // 40
            'registrationPayDate',
            'entryDate',
            'leaveDate',
            'patrolOrTroopLeaderId',
            'patrolName', // 45
            'patrolParticipantCount',
            'istSkills',
            'istPreferredPosition',
            'driverLicense',
            'tieCode', // 50
            'deals',
        ]];

        $subcampLabels = $this->getTranslatedSubcampLabels($event);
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
                    $subcampLabels[$participant->getGroupSubcamp() ?? ''] ?? '', // 5
                    $participant->firstName ?? '',
                    $participant->lastName ?? '',
                    $participant->nickname ?? '',
                    $participant->permanentResidence ?? '',
                    $participant->telephoneNumber ?? '', // 10
                    $participant->gender ?? '',
                    $participant->country ?? '',
                    $participant->getUserButNotNull()->email,
                    $participant->email ?? '',
                    $participant->scoutUnit ?? '', // 15
                    $participant->languages ?? '',
                    $participant->birthDate !== null ? $participant->birthDate->format('d. m. Y') : '',
                    $participant->birthDate !== null ? (string)$participant->getAgeAtStartOfEvent() : '',
                    $participant->birthPlace ?? '',
                    $participant->healthProblems ?? '', // 20
                    $participant->medicaments ?? '',
                    $participant->psychicalHealthProblems ?? '',
                    $this->translator->trans($participant->foodPreferences ?? ''),
                    $participant->foodPreferences ?? '',
                    $participant->idNumber ?? '', // 25
                    $participant->scarf ?? '',
                    $this->translator->trans($participant->swimming ?? ''),
                    $this->translator->trans($participant->getTshirtSize() ?? '')
                        . ' - ' . $this->translator->trans($participant->getTshirtShape() ?? ''),
                    $participant->arrivalDate !== null ? $participant->arrivalDate->format('d. m. Y') : '',
                    $participant->departureDate !== null ? $participant->departureDate->format('d. m. Y') : '', // 30
                    $participant->uploadedParentalConsentOriginalFilename ?? '',
                    $participant->uploadedHospitalConsentOriginalFilename ?? '',
                    $participant->uploadedChildWorkCertOriginalFilename ?? '',
                    $participant->uploadedAdultEventCertOriginalFilename ?? '',
                    $participant->printedHandbook !== null ? (string)$participant->printedHandbook : '', // 35
                    $participant->emergencyContact ?? '',
                    $participant->notes ?? '',
                    $participant->updatedAt?->format('d. m. Y H:i:s') ?? '',
                    $participant->registrationCloseDate?->format('d. m. Y H:i:s') ?? '',
                    $participant->registrationApproveDate?->format('d. m. Y H:i:s') ?? '', // 40
                    $participant->registrationPayDate?->format('d. m. Y H:i:s') ?? '',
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
            ['programme', 'section', 'start', 'end', 'place', 'subcamps', 'participant'],
            $canSeeEmail ? ['email'] : [],
            ['role', 'subcamp', 'enrolled at'],
        )];

        $enrolmentsByProgramme = $this->programmeEnrolmentRepository
            ->findActiveForEventGroupedByProgramme($event);
        $subcampLabels = $this->getTranslatedSubcampLabels($event);
        foreach ($this->programmeRepository->findActiveForEvent($event) as $programme) {
            if ($programme->isAutoenrolled) {
                continue;
            }
            $programmeSubcamps = implode(', ', array_intersect_key($subcampLabels, array_flip($programme->subcamps)));
            foreach ($enrolmentsByProgramme[$programme->id] ?? [] as $enrolment) {
                $participant = $enrolment->participant;
                $rows[] = array_merge(
                    [
                        $programme->name,
                        $programme->section->name,
                        $programme->start->format('Y-m-d H:i'),
                        $programme->end->format('Y-m-d H:i'),
                        $programme->getPlaceName(),
                        $programmeSubcamps,
                        $participant->getFullName(),
                    ],
                    $canSeeEmail ? [$participant->getUserButNotNull()->email] : [],
                    [
                        $participant->getRoleOrFail()->value,
                        $subcampLabels[$participant->getGroupSubcamp() ?? ''] ?? '',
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
        $subcampCodes = array_keys($event->eventType->getSubcampOptions());

        return array_merge(
            [ProgrammeListRow::HEADER],
            array_map(
                static fn (Programme $programme): array => ProgrammeListRow::fromProgramme($programme, $subcampCodes)
                    ->toCells(),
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

        $dealSlugsWithRow = array_map(static fn (Deal $deal): string => $deal->slug, $participant->deals);
        $eventType = $participant->getUserButNotNull()->event->eventType;
        foreach ($eventType->getEventDeals($participant->getRoleOrFail()) as $eventDeal) {
            if (in_array($eventDeal->slug, $dealSlugsWithRow, true) === false) {
                $parts[] = sprintf('%s=pending', $eventDeal->slug);
            }
        }

        return implode(' | ', $parts);
    }

    /**
     * @return array<string, string> subcamp code => translated label
     */
    private function getTranslatedSubcampLabels(Event $event): array
    {
        return array_map($this->translator->trans(...), $event->eventType->getSubcampOptions());
    }
}
