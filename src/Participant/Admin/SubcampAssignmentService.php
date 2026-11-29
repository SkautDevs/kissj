<?php

declare(strict_types=1);

namespace kissj\Participant\Admin;

use kissj\Event\Event;
use kissj\Import\PastedSheetReader;
use kissj\Orm\Order;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\Patrol\PatrolLeader;
use kissj\Participant\Troop\TroopLeader;
use kissj\Participant\Troop\TroopParticipant;
use kissj\User\User;
use kissj\User\UserStatus;
use LogicException;
use Psr\Log\LoggerInterface;

readonly class SubcampAssignmentService
{
    public const array HEADER = ['id', 'patrolName', 'firstName', 'lastName', 'members', 'subcamp'];

    private const string ID_PATTERN = '/^[1-9][0-9]*$/';
    private const array ACTIVE_STATUSES = [
        UserStatus::Open,
        UserStatus::Closed,
        UserStatus::Approved,
        UserStatus::Paid,
    ];

    public function __construct(
        private ParticipantRepository $participantRepository,
        private PastedSheetReader $pastedSheetReader,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @return list<list<string>>
     */
    public function getSheetRows(Event $event): array
    {
        return [
            self::HEADER,
            ...array_values(array_map(
                fn (PatrolLeader|TroopLeader $leader): array => [
                    (string)$leader->id,
                    $leader->patrolName ?? '',
                    $leader->firstName ?? '',
                    $leader->lastName ?? '',
                    (string)$this->countMembers($leader),
                    $leader->subcamp ?? '',
                ],
                $this->findLeaders($event),
            )),
        ];
    }

    public function preview(Event $event, string $pasted): SubcampAssignmentPreview
    {
        $leaders = $this->findLeaders($event);
        $sheet = $this->pastedSheetReader->read($pasted, count(self::HEADER));
        $rows = $sheet->rows;

        if (($rows[0] ?? null) !== self::HEADER) {
            return $this->createPreview(
                $event,
                $leaders,
                [new SubcampAssignmentProblem(1, SubcampAssignmentProblemType::InvalidHeader, $sheet->headerLine)],
                [],
                0,
            );
        }
        unset($rows[0]);

        $subcampCodes = array_keys($event->eventType->getSubcampOptions());
        $problems = [];
        $changes = [];
        $unchangedCount = 0;
        $seenIds = [];
        foreach ($rows as $offset => $cells) {
            $rowNumber = $offset + 1;
            if (array_filter($cells, static fn (string $cell): bool => $cell !== '') === []) {
                continue;
            }

            if (count($cells) !== count(self::HEADER)) {
                $problems[] = new SubcampAssignmentProblem(
                    $rowNumber,
                    SubcampAssignmentProblemType::WrongCellCount,
                    (string)count($cells),
                );

                continue;
            }

            $idCell = $cells[0];
            $subcampCell = $cells[5];
            $rowProblems = $this->findIdProblems($rowNumber, $idCell, $leaders, $seenIds);
            if ($subcampCell !== '' && in_array($subcampCell, $subcampCodes, true) === false) {
                $rowProblems[] = new SubcampAssignmentProblem(
                    $rowNumber,
                    SubcampAssignmentProblemType::UnknownSubcamp,
                    $subcampCell,
                );
            }
            if (preg_match(self::ID_PATTERN, $idCell) === 1) {
                $seenIds[(int)$idCell] = true;
            }
            if ($rowProblems !== []) {
                array_push($problems, ...$rowProblems);

                continue;
            }

            $leader = $leaders[(int)$idCell];
            $newSubcamp = $subcampCell === '' ? null : $subcampCell;
            if ($leader->subcamp === $newSubcamp) {
                $unchangedCount++;

                continue;
            }

            $changes[] = new SubcampAssignmentChange($rowNumber, $leader, $leader->subcamp, $newSubcamp);
        }

        return $this->createPreview($event, $leaders, $problems, $changes, $unchangedCount);
    }

    public function apply(Event $event, string $pasted, User $user): SubcampAssignmentPreview
    {
        $preview = $this->preview($event, $pasted);
        if ($preview->canApply() === false) {
            return $preview;
        }

        $this->participantRepository->transactional(function () use ($preview): void {
            foreach ($preview->changes as $change) {
                $change->leader->subcamp = $change->newSubcamp;
                $this->participantRepository->persist($change->leader);
            }
        });

        $this->logger->info('Applied subcamp assignment', [
            'changedCount' => count($preview->changes),
            'userId' => $user->id,
        ]);

        return $preview;
    }

    /**
     * @return array<int, PatrolLeader|TroopLeader>
     */
    private function findLeaders(Event $event): array
    {
        $participants = $this->participantRepository->getAllParticipantsWithStatus(
            $event->eventType->getSubcampAssignmentRoles(),
            self::ACTIVE_STATUSES,
            $event,
            orders: [new Order('participant.id')],
        );

        $leaders = [];
        foreach ($participants as $participant) {
            if (($participant instanceof PatrolLeader || $participant instanceof TroopLeader) === false) {
                throw new LogicException('Subcamp assignment found a participant who is not a group leader');
            }

            $leaders[$participant->id] = $participant;
        }

        return $leaders;
    }

    private function countMembers(PatrolLeader|TroopLeader $leader): int
    {
        return 1 + ($leader instanceof PatrolLeader
            ? $leader->getPatrolParticipantsCount()
            : count(array_filter(
                $leader->troopParticipants,
                static fn (TroopParticipant $troopParticipant): bool => in_array(
                    $troopParticipant->getUserButNotNull()->status,
                    self::ACTIVE_STATUSES,
                    true,
                ),
            )));
    }

    /**
     * @param array<int, PatrolLeader|TroopLeader> $leaders
     * @param array<int, true> $seenIds
     * @return list<SubcampAssignmentProblem>
     */
    private function findIdProblems(int $rowNumber, string $idCell, array $leaders, array $seenIds): array
    {
        if (preg_match(self::ID_PATTERN, $idCell) !== 1) {
            return [new SubcampAssignmentProblem($rowNumber, SubcampAssignmentProblemType::InvalidId, $idCell)];
        }

        $id = (int)$idCell;
        if (isset($leaders[$id]) === false) {
            return [new SubcampAssignmentProblem($rowNumber, SubcampAssignmentProblemType::UnknownId, $idCell)];
        }

        if (isset($seenIds[$id])) {
            return [new SubcampAssignmentProblem($rowNumber, SubcampAssignmentProblemType::DuplicateId, $idCell)];
        }

        return [];
    }

    /**
     * @param array<int, PatrolLeader|TroopLeader> $leaders
     * @param list<SubcampAssignmentProblem> $problems
     * @param list<SubcampAssignmentChange> $changes
     */
    private function createPreview(
        Event $event,
        array $leaders,
        array $problems,
        array $changes,
        int $unchangedCount,
    ): SubcampAssignmentPreview {
        $subcampsAfterSaving = array_map(
            static fn (PatrolLeader|TroopLeader $leader): ?string => $leader->subcamp,
            $leaders,
        );
        foreach ($changes as $change) {
            $subcampsAfterSaving[$change->leader->id] = $change->newSubcamp;
        }

        $headcountsBySubcamp = array_fill_keys(array_keys($event->eventType->getSubcampOptions()), 0);
        $unassignedHeadcount = 0;
        foreach ($leaders as $id => $leader) {
            $subcamp = $subcampsAfterSaving[$id];
            if ($subcamp === null || array_key_exists($subcamp, $headcountsBySubcamp) === false) {
                $unassignedHeadcount += $this->countMembers($leader);

                continue;
            }

            $headcountsBySubcamp[$subcamp] += $this->countMembers($leader);
        }

        return new SubcampAssignmentPreview(
            $problems,
            $changes,
            $unchangedCount,
            $headcountsBySubcamp,
            $unassignedHeadcount,
            sha1(json_encode(array_map(
                static fn (SubcampAssignmentChange $change): array => [
                    $change->leader->id,
                    $change->oldSubcamp,
                    $change->newSubcamp,
                ],
                $changes,
            ), JSON_THROW_ON_ERROR)),
        );
    }
}
