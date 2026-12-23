<?php

declare(strict_types=1);

namespace kissj\Participant;

use Collator;
use DateTimeInterface;
use Dibi\Fluent as DibiFluent;
use Dibi\Row;
use kissj\Application\DateTimeUtils;
use kissj\Entry\EntryParticipant;
use kissj\Entry\EntryStatus;
use kissj\Event\Event;
use kissj\Event\EventType\Cej\EventTypeCej;
use kissj\Event\EventType\EventType;
use kissj\Orm\EntityNotFoundException;
use kissj\Orm\Order;
use kissj\Orm\Repository;
use kissj\Participant\Admin\StatisticUserValueObject;
use kissj\Participant\Patrol\PatrolLeader;
use kissj\Participant\Patrol\PatrolParticipant;
use kissj\Participant\TechnicalTeam\TechnicalTeamLeader;
use kissj\Participant\TechnicalTeam\TechnicalTeamParticipant;
use kissj\Participant\Troop\TroopLeader;
use kissj\Participant\Troop\TroopParticipant;
use kissj\Programme\Programme;
use kissj\User\User;
use kissj\User\UserRole;
use kissj\User\UserStatus;
use LeanMapper\Fluent;
use LogicException;
use RuntimeException;

/**
 * @method Participant getOneBy(mixed[] $criteria)
 * @method Participant|null findOneBy(mixed[] $criteria, Order[] $orders = [])
 * @method Participant[] findBy(mixed[] $criteria, Order[] $orders = [])
 */
class ParticipantRepository extends Repository
{
    public function lock(Participant $participant): void
    {
        $this->lockRow($participant->id);
    }

    public function lockInIdOrder(Participant ...$participants): void
    {
        usort($participants, static fn (Participant $a, Participant $b): int => $a->id <=> $b->id);

        array_map(fn (Participant $participant) => $this->lockRow($participant->id), $participants);
    }

    /**
     * @param list<ParticipantRole>$roles
     * @param list<UserStatus>$statuses
     * @param list<Order> $orders
     * @return Participant[]
     */
    public function getAllParticipantsWithStatus(
        array $roles,
        array $statuses,
        Event $event,
        ?User $adminUser = null,
        array $orders = [],
        bool $filterEmptyParticipants = false,
        ?int $limit = null,
        bool $sortedByTroopOrPatrol = false,
    ): array {
        $qb = $this->createFluent();

        $qb->join('user')->as('u')->on('u.id = participant.user_id');

        $qb->where('participant.role IN %in', $roles);
        $qb->where('u.role = %s', UserRole::Participant);
        $qb->where('u.status IN %in', $statuses);
        $qb->where('u.event_id = %i', $event->id);

        $this->addOrdersBy($qb, $orders);

        if ($adminUser instanceof User) {
            $this->addFilterAdminParticipants($qb, $adminUser);
        }

        if ($limit !== null) {
            $qb->limit($limit);
        }

        /** @var list<Row> $rows */
        $rows = $qb->fetchAll();
        /** @var Participant[] $participants */
        $participants = $this->createEntities($rows);

        $rolesWithoutOwnUser = $this->filterRolesWithoutOwnUser($roles);
        if ($rolesWithoutOwnUser !== []) {
            $qb = $this->createFluent();

            $qb->join('participant')->as('pl')->on('pl.id = participant.patrol_leader_id');
            $qb->join('user')->as('u')->on('u.id = pl.user_id');

            $qb->where('participant.role IN %in', $rolesWithoutOwnUser);
            $qb->where('u.status IN %in', $statuses);
            $qb->where('u.event_id = %i', $event->id);

            $this->addOrdersBy($qb, $orders);

            if ($adminUser instanceof User) {
                $this->addFilterAdminParticipants($qb, $adminUser);
            }
            /** @var list<Row> $rows */
            $rows = $qb->fetchAll();
            /** @var Participant[] $participants */
            $participants = [...$participants, ...$this->createEntities($rows)];
        }

        if ($filterEmptyParticipants) {
            $participants = $this->filterEmptyParticipants($participants);
        }

        if ($sortedByTroopOrPatrol) {
            $participants = $this->sortParticipantsBasedOnTroopOrPatrol($participants);
        }

        return $participants;
    }

    /**
     * Roles without own user (patrol and technical team participants) are left out on purpose:
     * the programme API contract's role read lists only roles whose participants register themselves.
     *
     * @return array<string, list<int>> role code => ascending participant ids
     */
    public function findParticipantIdsByRole(Event $event): array
    {
        $qb = $this->createParticipantIdsQuery($event, 'participant.role, participant.id');

        $idsByRole = [];
        foreach ($qb->fetchAll() as $row) {
            $role = $row['role'];
            $id = $row['id'];
            if (is_string($role) === false || is_numeric($id) === false) {
                throw new LogicException('participant role row carries an unexpected role or id type');
            }

            $idsByRole[$role][] = (int)$id;
        }

        return $idsByRole;
    }

    /**
     * @return list<int> ascending participant ids
     */
    public function findParticipantIdsForAutoenrolledProgramme(Programme $programme): array
    {
        $qb = $this->createParticipantIdsQuery($programme->event, 'participant.id');
        $qb->where('participant.role IN %in', $programme->roles);
        if ($programme->subcamps !== []) {
            $this->joinLeader($qb);
            $qb->where('%sql IN %in', $this->groupSubcampSql(), $programme->subcamps);
        }

        return $this->fetchParticipantIds($qb);
    }

    /**
     * A participant without a deal row never opened the deal, so it has not finished it.
     *
     * @param list<ParticipantRole> $roles
     * @return list<int> ascending participant ids
     */
    public function findParticipantIdsWithoutDoneDeal(Event $event, string $slug, array $roles): array
    {
        $qb = $this->createParticipantIdsQuery($event, 'participant.id');
        $qb->where('participant.role IN %in', $roles);
        $qb->leftJoin('deal')->as('d')->on('d.participant_id = participant.id')
            ->and('d.slug = %s', $slug)
            ->and('d.is_done = %b', true);
        $qb->where('d.id IS NULL');

        return $this->fetchParticipantIds($qb);
    }

    /**
     * @return array<string, list<int>> subcamp code => ascending participant ids
     */
    public function findParticipantIdsBySubcamp(Event $event): array
    {
        $qb = $this->createParticipantIdsQuery(
            $event,
            'participant.id, %sql AS group_subcamp',
            $this->groupSubcampSql(),
        );
        $this->joinLeader($qb);

        $idsBySubcamp = [];
        foreach ($qb->fetchAll() as $row) {
            $subcamp = $row['group_subcamp'];
            $id = $row['id'];
            if ($subcamp === null) {
                continue;
            }

            if (is_string($subcamp) === false || is_numeric($id) === false) {
                throw new LogicException('participant subcamp row carries an unexpected subcamp or id type');
            }

            $idsBySubcamp[$subcamp][] = (int)$id;
        }

        return $idsBySubcamp;
    }

    /**
     * @return list<array{id: int, role: ?string, subcamp: ?string}> ascending by id
     */
    public function findPaidParticipantsForEnrolments(Event $event): array
    {
        $qb = $this->createParticipantIdsQuery(
            $event,
            'participant.id, participant.role, %sql AS group_subcamp',
            $this->groupSubcampSql(),
        );
        $this->joinLeader($qb);
        $qb->where('u.status = %s', UserStatus::Paid);

        return array_map(static function (Row $row): array {
            $id = $row['id'];
            $role = $row['role'];
            $subcamp = $row['group_subcamp'];
            if (
                is_numeric($id) === false
                || ($role !== null && is_string($role) === false)
                || ($subcamp !== null && is_string($subcamp) === false)
            ) {
                throw new LogicException('paid participant row carries an unexpected id, role or subcamp type');
            }

            return ['id' => (int)$id, 'role' => $role, 'subcamp' => $subcamp];
        }, $qb->fetchAll());
    }

    private function groupSubcampSql(): string
    {
        return $this->connection->translate(
            'CASE WHEN participant.role IN %in THEN participant.subcamp'
            . ' WHEN participant.role = %s THEN leader.subcamp END',
            [ParticipantRole::PatrolLeader, ParticipantRole::TroopLeader],
            ParticipantRole::TroopParticipant,
        );
    }

    private function joinLeader(DibiFluent $qb): void
    {
        $qb->leftJoin($this->getTable())->as('leader')->on('leader.id = participant.patrol_leader_id');
    }

    /**
     * @return list<int>
     */
    private function fetchParticipantIds(DibiFluent $qb): array
    {
        return array_map(static function (Row $row): int {
            $id = $row['id'];
            if (is_numeric($id) === false) {
                throw new LogicException('participant id row carries an unexpected id type');
            }

            return (int)$id;
        }, $qb->fetchAll());
    }

    private function createParticipantIdsQuery(Event $event, string $select, mixed ...$selectArguments): DibiFluent
    {
        $rolesWithOwnUser = array_values(array_filter(
            ParticipantRole::all(),
            static fn (ParticipantRole $role): bool => $role->hasOwnUser(),
        ));

        $qb = $this->connection->select($select, ...$selectArguments)->from($this->getTable());
        $qb->join('user')->as('u')->on('u.id = participant.user_id');

        $qb->where('participant.role IN %in', $rolesWithOwnUser);
        $qb->where('u.role = %s', UserRole::Participant);
        $qb->where('u.status IN %in', [
            UserStatus::Open,
            UserStatus::Closed,
            UserStatus::Approved,
            UserStatus::Paid,
        ]);
        $qb->where('u.event_id = %i', $event->id);
        $qb->orderBy('participant.id')->asc();

        return $qb;
    }

    /**
     * @param ParticipantRole[] $roles
     * @return list<ParticipantRole>
     */
    private function filterRolesWithoutOwnUser(array $roles): array
    {
        return array_values(array_filter(
            $roles,
            fn (ParticipantRole $role): bool => $role->hasOwnUser() === false,
        ));
    }

    /**
     * @param list<ParticipantRole> $roles
     * @return list<Participant>
     */
    public function getParticipantsForBadges(Event $event, array $roles): array
    {
        $participants = $this->getAllParticipantsWithStatus(
            $roles,
            [UserStatus::Approved, UserStatus::Paid],
            $event,
        );

        // Patrol and technical team participants may be returned twice by the leader-status expansion, so dedupe by id.
        $sortable = [];
        foreach ($participants as $participant) {
            $sortable[$participant->id] = [
                'groupKey' => $this->badgeGroupKey($participant),
                'displayedName' => $this->getSortableDisplayName($participant),
                'participant' => $participant,
            ];
        }
        $sortable = array_values($sortable);

        // sorts names case-insensitive and diacritics in order
        $collator = new Collator('cs_CZ');

        // group each patrol/troop together, then order by displayed name within the group
        usort($sortable, function (array $a, array $b) use ($collator): int {
            $groupComparison = strcmp($a['groupKey'], $b['groupKey']);

            return $groupComparison !== 0
                ? $groupComparison
                : (int)$collator->compare($a['displayedName'], $b['displayedName']);
        });

        return array_map(fn (array $row): Participant => $row['participant'], $sortable);
    }

    private function badgeGroupKey(Participant $participant): string
    {
        if ($participant instanceof PatrolParticipant) {
            return 'patrol-' . $this->padId($participant->patrolLeader->id);
        }
        if ($participant instanceof PatrolLeader) {
            return 'patrol-' . $this->padId($participant->id);
        }
        if ($participant instanceof TroopParticipant) {
            return 'troop-' . $this->padId($participant->troopLeader->id ?? $participant->id);
        }
        if ($participant instanceof TroopLeader) {
            return 'troop-' . $this->padId($participant->id);
        }
        if ($participant instanceof TechnicalTeamParticipant) {
            return 'ttl-' . $this->padId($participant->technicalTeamLeader->id);
        }
        if ($participant instanceof TechnicalTeamLeader) {
            return 'ttl-' . $this->padId($participant->id);
        }

        $role = $participant->role;

        return 'role-' . ($role instanceof ParticipantRole ? $role->value : '');
    }

    // zero-pad the id so the string group keys sort numerically instead of lexicographically
    private function padId(int $id): string
    {
        return sprintf('%010d', $id);
    }

    private function getSortableDisplayName(Participant $participant): string
    {
        if ($participant->nickname !== null) {
            return $participant->nickname;
        }

        return trim(($participant->firstName ?? '') . ' ' . ($participant->lastName ?? ''));
    }

    /**
     * @param ParticipantRole[] $roles
     * @param UserStatus[] $statuses
     */
    public function getParticipantsCount(
        array $roles,
        array $statuses,
        Event $event,
        bool $restrictToContingent = false,
        ?string $contingent = null,
    ): int {
        $qb = $this->connection->select('COUNT(*)')->from($this->getTable());

        $qb->join('user')->as('u')->on('u.id = participant.user_id');

        $qb->where('participant.role IN %in', $roles);
        $qb->where('u.role = %s', UserRole::Participant);
        $qb->where('u.status IN %in', $statuses);
        $qb->where('u.event_id = %i', $event->id);
        if ($restrictToContingent) {
            $this->addContingentCondition($qb, $contingent);
        }

        /** @var int $count */
        $count = $qb->fetchSingle();

        // patrol and technical team participants have no own user - counted through their leader,
        // mirroring getAllParticipantsWithStatus()
        $rolesWithoutOwnUser = $this->filterRolesWithoutOwnUser($roles);
        if ($rolesWithoutOwnUser !== []) {
            $qb = $this->connection->select('COUNT(*)')->from($this->getTable());

            $qb->join('participant')->as('pl')->on('pl.id = participant.patrol_leader_id');
            $qb->join('user')->as('u')->on('u.id = pl.user_id');

            $qb->where('participant.role IN %in', $rolesWithoutOwnUser);
            $qb->where('u.status IN %in', $statuses);
            $qb->where('u.event_id = %i', $event->id);
            if ($restrictToContingent) {
                $this->addContingentCondition($qb, $contingent);
            }

            /** @var int $patrolParticipantsCount */
            $patrolParticipantsCount = $qb->fetchSingle();

            $count += $patrolParticipantsCount;
        }

        return $count;
    }

    private function addContingentCondition(DibiFluent $qb, ?string $contingent): void
    {
        if ($contingent === null) {
            $qb->where('participant.contingent IS NULL');

            return;
        }

        $qb->where('participant.contingent = %s', $contingent);
    }

    public function isParticipantVisibleToAdmin(int $participantId, User $adminUser): bool
    {
        if ($adminUser->isTopAdmin()) {
            return true;
        }

        $participant = $this->findOneBy(['id' => $participantId]);
        if ($participant === null) {
            return false;
        }

        $qb = $this->createFluent();
        $qb->join('user')->as('u')->on('u.id = participant.user_id');
        $qb->where('u.event_id = %i', $adminUser->event->id);
        $qb->where('participant.id = %i', match (true) {
            $participant instanceof PatrolParticipant => $participant->patrolLeader->id,
            $participant instanceof TroopParticipant => $participant->troopLeader->id ?? $participant->id,
            $participant instanceof TechnicalTeamParticipant => $participant->technicalTeamLeader->id,
            default => $participant->id,
        });
        $this->addFilterAdminParticipants($qb, $adminUser);

        return $qb->fetch() !== null;
    }

    private function addFilterAdminParticipants(Fluent $qb, User $adminUser): void
    {
        switch ($adminUser->role) {
            case UserRole::Admin:
                // allow all
                break;
            case UserRole::IstAdmin:
                $qb->where('participant.role = %s', ParticipantRole::Ist);
                break;
            case UserRole::ContingentAdminCs:
                $qb->where('participant.contingent = %s', EventTypeCej::CONTINGENT_CZECHIA);
                break;
            case UserRole::ContingentAdminSk:
                $qb->where('participant.contingent = %s', EventTypeCej::CONTINGENT_SLOVAKIA);
                break;
            case UserRole::ContingentAdminPl:
                $qb->where('participant.contingent = %s', EventTypeCej::CONTINGENT_POLAND);
                break;
            case UserRole::ContingentAdminHu:
                $qb->where('participant.contingent = %s', EventTypeCej::CONTINGENT_HUNGARY);
                break;
            case UserRole::ContingentAdminEu:
                $qb->where('participant.contingent = %s', EventTypeCej::CONTINGENT_EUROPEAN);
                break;
            case UserRole::ContingentAdminRo:
                $qb->where('participant.contingent = %s', EventTypeCej::CONTINGENT_ROMANIA);
                break;
            case UserRole::Participant:
                throw new RuntimeException('UserRole Participant is used as administrator');
        }
    }

    /**
     * @return Participant[]
     */
    public function getPaidParticipantsWithExactPayments(Event $event, int $countPayments, int $limit): array
    {
        $participants = $this->getAllParticipantsWithStatus(
            [
                ParticipantRole::Ist,
                ParticipantRole::TroopLeader,
                ParticipantRole::TroopParticipant,
            ],
            [
                UserStatus::Paid,
            ],
            $event,
            orders: [new Order('participant.id')],
            limit: $limit,
        );

        # TODO optimize - non urgent, it is used only for events with multiple payments
        $participants = array_filter($participants, function (Participant $participant) use ($countPayments): bool {
            return count($participant->getNoncanceledPayments()) === $countPayments;
        });

        return $participants;
    }

    /**
     * @param Participant[] $participants
     * @return Participant[]
     */
    private function filterEmptyParticipants(array $participants): array
    {
        return array_filter(
            $participants,
            fn (Participant $participant): bool => $participant->isFullNameNotEmpty(),
        );
    }

    /**
     * @param Participant[] $participants
     * @return list<Participant>
     */
    private function sortParticipantsBasedOnTroopOrPatrol(array $participants): array
    {
        usort(
            $participants,
            function (Participant $a, Participant $b) {
                if ($a instanceof PatrolParticipant && $b instanceof PatrolParticipant) {
                    return $a->patrolLeader->id <=> $b->patrolLeader->id;
                }

                if ($a instanceof TechnicalTeamParticipant && $b instanceof TechnicalTeamParticipant) {
                    return $a->technicalTeamLeader->id <=> $b->technicalTeamLeader->id;
                }

                if ($a instanceof TroopParticipant && $b instanceof TroopParticipant) {
                    return ($a->troopLeader->id ?? $a->id) <=> ($b->troopLeader->id ?? $b->id);
                }

                return $a->id <=> $b->id;
            },
        );

        return $participants;
    }

    /**
     * @return array<string,int>
     */
    public function getIstArrivalStatistic(
        Event $event,
    ): array {
        // COUNT(*) needs an explicit alias: postgres names an unaliased aggregate column
        // "count" implicitly, sqlite does not, and fetchPairs() below needs the same name
        // on both drivers
        $qb = $this->connection
            ->select('date(participant.arrival_date) as ad, COUNT(*) as count')
            ->from($this->getTable());
        $qb->join('user')->as('u')->on('u.id = participant.user_id');

        $qb->where('participant.role = %s', ParticipantRole::Ist);
        $qb->where('u.role = %s', UserRole::Participant);
        $qb->where('u.status = %s', UserStatus::Paid);
        $qb->where('u.event_id = %i', $event->id);

        $qb->groupBy('date(participant.arrival_date)');
        $qb->orderBy('date(participant.arrival_date)');

        /** @var array<string,int> $rows */
        $rows = $qb->fetchPairs('ad', 'count');

        return $rows;
    }

    public function countEntered(Event $event): int
    {
        $qb = $this->getQueryBuilderCountForPaidParticipants($event);
        $qb->where('participant.entry_date IS NOT NULL');

        /** @var string $countParticipants */
        $countParticipants = $qb->fetchSingle();

        $qb = $this->getQueryBuilderCountForPaidPatrolParticipants($event);
        $qb->where('participant.entry_date IS NOT NULL');

        /** @var string $countPatrolParticipants */
        $countPatrolParticipants = $qb->fetchSingle();

        return (int)$countParticipants + (int)$countPatrolParticipants;
    }

    /**
     * @return array<string,int>
     */
    public function getEntryStatisticGlobal(
        Event $event,
    ): array {
        return [
            'coming' => $this->countEntryComing($event),
            'arrived' => $this->countEntryArrived($event),
            'leave' => $this->countEntryLeave($event),
        ];
    }

    /**
     * @return array<string,array<string,int>>
     */
    public function getEntryStatisticForAllowedRoles(Event $event): array
    {
        $entries = [];
        if ($event->allowPatrols) {
            $entries[ParticipantRole::PatrolLeader->value]
                = $this->getEntryStatisticForRole($event, ParticipantRole::PatrolLeader);
        }

        if ($event->allowTroops) {
            $entries[ParticipantRole::TroopLeader->value]
                = $this->getEntryStatisticForRole($event, ParticipantRole::TroopLeader);
        }

        if ($event->allowIsts) {
            $entries[ParticipantRole::Ist->value]
                = $this->getEntryStatisticForRole($event, ParticipantRole::Ist);
        }

        if ($event->allowTechnicalTeams) {
            $entries[ParticipantRole::TechnicalTeamLeader->value]
                = $this->getEntryStatisticForRole($event, ParticipantRole::TechnicalTeamLeader);
        }

        return $entries;
    }

    /**
     * @return array<string,int>
     */
    public function getEntryStatisticForRole(
        Event $event,
        ParticipantRole $participantRole,
    ): array {
        return [
            'coming' => $this->countEntryComing($event, $participantRole),
            'arrived' => $this->countEntryArrived($event, $participantRole),
            'leave' => $this->countEntryLeave($event, $participantRole),
        ];
    }

    public function getStatistic(
        Event $event,
        ParticipantRole $role,
        ?string $contingent = null,
    ): StatisticUserValueObject {
        // COUNT(*) needs an explicit alias: postgres names an unaliased aggregate column
        // "count" implicitly, sqlite does not, and fetchPairs() below needs the same name
        // on both drivers
        $qb = $this->connection->select('u.status, COUNT(*) as count')->from($this->getTable());
        $qb->join('user')->as('u')->on('u.id = participant.user_id');

        $qb->where('u.event_id = %i', $event->id);
        $qb->where('participant.role = %s', $role);
        if ($contingent !== null) {
            $qb->where('participant.contingent = %s', $contingent);
        }

        $qb->where('u.role = %s', UserRole::Participant);
        $qb->groupBy('u.status');

        /** @var array<string, int> $rows */
        $rows = $qb->fetchPairs('status', 'count');

        return new StatisticUserValueObject(
            $rows[UserStatus::Open->value] ?? 0,
            $rows[UserStatus::Closed->value] ?? 0,
            $rows[UserStatus::Approved->value] ?? 0,
            $rows[UserStatus::Paid->value] ?? 0,
        );
    }

    public function getParticipantFromUser(User $user): Participant
    {
        return $this->getOneBy(['user' => $user]);
    }

    public function findParticipantFromUser(?User $user): ?Participant
    {
        if ($user === null) {
            return null;
        }

        return $this->findOneBy(['user' => $user]);
    }

    public function findOneByEntryCodeAndEvent(string $entryCode, Event $event): ?Participant
    {
        $qb = $this->createFluent();
        $qb->join('user')->as('u')->on('u.id = participant.user_id');
        $qb->where('u.event_id = %i', $event->id);
        $qb->where('participant.entry_code = %s', $entryCode);

        return $this->fetchOneParticipant($qb);
    }

    public function findOneByTieCodeAndEvent(string $tieCode, Event $authorizedEvent): ?Participant
    {
        return $this->fetchOneParticipant($this->createTieCodeFluent($tieCode, $authorizedEvent));
    }

    private function createTieCodeFluent(string $tieCode, Event $authorizedEvent): Fluent
    {
        // scoped in the query - a transfer recipient must belong to the authorized event
        $qb = $this->createFluent();
        $qb->join('user')->as('u')->on('u.id = participant.user_id');
        $qb->where('u.event_id = %i', $authorizedEvent->id);
        $qb->where('participant.tie_code = %s', strtoupper($tieCode));

        return $qb;
    }

    private function fetchOneParticipant(Fluent $qb): ?Participant
    {
        /** @var (Row&iterable<string, mixed>)|null $row */
        $row = $qb->fetch();
        if ($row === null) {
            return null;
        }

        $participant = $this->createEntity($row);
        if (!$participant instanceof Participant) {
            return null;
        }

        return $participant;
    }

    public function findParticipantByUploadedFilename(string $filename, Event $event): ?Participant
    {
        $qb = $this->createFluent();
        $qb->join('user')->as('u')->on('u.id = participant.user_id');
        $qb->where('u.event_id = %i', $event->id);

        $conditions = array_map(
            fn (string $id) => 'participant.uploaded_'
                . strtolower((string)preg_replace('/[A-Z]/', '_$0', $id))
                . '_filename = %s',
            Participant::FILE_ITEM_IDS,
        );
        $params = array_fill(0, count(Participant::FILE_ITEM_IDS), $filename);
        $qb->where('(' . implode(' OR ', $conditions) . ')', ...$params);

        /** @var (Row&iterable<string, mixed>)|null $row */
        $row = $qb->fetch();

        if ($row === null) {
            return null;
        }

        $participant = $this->createEntity($row);
        if (!$participant instanceof Participant) {
            return null;
        }

        return $participant;
    }

    public function findParticipantById(int $participantId, Event $event): ?Participant
    {
        $participant = $this->findOneBy(['id' => $participantId]);
        if ($participant === null) {
            return null;
        }

        if ($participant->getUserButNotNull()->event->id !== $event->id) {
            return null;
        }

        return $participant;
    }

    public function getParticipantById(int $participantId, Event $event): Participant
    {
        $participant = $this->findParticipantById($participantId, $event);
        if ($participant === null) {
            throw new EntityNotFoundException(sprintf('Participant with ID %s not found', $participantId));
        }

        return $participant;
    }

    /**
     * @return array<string, array<EntryParticipant>>
     */
    public function getParticipantsForEntry(Event $event, bool $paidOnly): array
    {
        $rows = $this->getRowsForEntryParticipant($event, [
            ParticipantRole::PatrolLeader,
            ParticipantRole::TroopLeader,
            ParticipantRole::Ist,
            ParticipantRole::Guest,
            ParticipantRole::OrganizingTeam,
            ParticipantRole::TechnicalTeamLeader,
        ], $paidOnly);

        $participants = [];
        foreach ($rows as $row) {
            /** @var string $role */
            $role = $row['role'];
            /** @var string $id */
            $id = $row['id'];
            $participants[$role][$id] = $this->mapDataToEntryParticipant($row, $event);
        }

        $rowsDependableParticipants = array_merge(
            $this->getRowsForEntryParticipant($event, [ParticipantRole::TroopParticipant], $paidOnly),
            $this->getRowsForEntryPatrolParticipant($event, $paidOnly),
        );

        foreach ($rowsDependableParticipants as $rowDependableParticipant) {
            /** @var string $dpId */
            $dpId = $rowDependableParticipant['id'];
            /** @var string $dpRole */
            $dpRole = $rowDependableParticipant['role'];
            /** @var string $dpPatrolLeaderId */
            $dpPatrolLeaderId = $rowDependableParticipant['patrol_leader_id'];

            $role = match ($dpRole) {
                ParticipantRole::TroopParticipant->value => ParticipantRole::TroopLeader->value,
                ParticipantRole::PatrolParticipant->value => ParticipantRole::PatrolLeader->value,
                ParticipantRole::TechnicalTeamParticipant->value => ParticipantRole::TechnicalTeamLeader->value,
                default => 'unknown',
            };

            $leader = $participants[$role][$dpPatrolLeaderId] ?? null;
            if ($leader instanceof EntryParticipant) {
                $leader->participants[$dpId]
                    = $this->mapDataToEntryParticipant($rowDependableParticipant, $event);
            }
        }

        return $participants;
    }

    /**
     * @param array<ParticipantRole> $participantRoles
     * @return list<Row>
     */
    private function getRowsForEntryParticipant(Event $event, array $participantRoles, bool $paidOnly): array
    {
        $qb = $this->connection->select('
            participant.id,
            participant.first_name,
            participant.last_name,
            participant.nickname,
            participant.patrol_name,
            participant.tie_code,
            participant.birth_date,
            participant.role,
            participant.patrol_leader_id,
            participant.entry_date,
            participant.leave_date,
            participant.tshirt,
            d.is_done AS sfh_done
        ')->from($this->getTable());

        $qb->join('user')->as('u')->on('u.id = participant.user_id');
        $qb->leftJoin('deal')->as('d')->on('participant.id = d.participant_id')->and('d.slug = %s', 'sfh');

        $qb->where('u.role = %s', UserRole::Participant);
        $qb->where('u.event_id = %i', $event->id);

        if ($paidOnly) {
            $qb->where('u.status = %s', UserStatus::Paid);
        }

        $qb->where('participant.role IN %in', $participantRoles);

        $this->addOrdersBy($qb, [new Order('participant.id')]);

        /** @var list<Row> $rows */
        $rows = $qb->fetchAll();

        return $rows;
    }

    /**
     * @return list<Row>
     */
    private function getRowsForEntryPatrolParticipant(Event $event, bool $paidOnly): array
    {
        $qb = $this->connection->select('
            participant.id,
            participant.first_name,
            participant.last_name,
            participant.nickname,
            participant.patrol_name,
            participant.tie_code,
            participant.birth_date,
            participant.role,
            participant.patrol_leader_id,
            participant.entry_date,
            participant.leave_date,
            participant.tshirt,
            d.is_done AS sfh_done
        ')->from($this->getTable());

        $qb->join('participant')->as('pl')->on('pl.id = participant.patrol_leader_id');
        $qb->join('user')->as('u')->on('u.id = pl.user_id');
        $qb->leftJoin('deal')->as('d')->on('participant.id = d.participant_id')->and('d.slug = %s', 'sfh');

        $qb->where('u.role = %s', UserRole::Participant);
        $qb->where('u.event_id = %i', $event->id);

        if ($paidOnly) {
            $qb->where('u.status = %s', UserStatus::Paid);
        }

        $qb->where(
            'participant.role IN %in',
            [ParticipantRole::PatrolParticipant, ParticipantRole::TechnicalTeamParticipant],
        );

        $this->addOrdersBy($qb, [new Order('participant.id')]);

        /** @var list<Row> $rows */
        $rows = $qb->fetchAll();

        return $rows;
    }

    private function mapDataToEntryParticipant(Row $row, Event $event): EntryParticipant
    {
        /** @var array{
         *     id: int,
         *     first_name: string|null,
         *     last_name: string|null,
         *     nickname: string|null,
         *     patrol_name: string|null,
         *     tie_code: string,
         *     birth_date: DateTimeInterface|string|null,
         *     patrol_leader_id: int|null,
         *     sfh_done: bool|int|null,
         *     entry_date: DateTimeInterface|string|null,
         *     leave_date: DateTimeInterface|string|null,
         *     tshirt: string|null,
         *     role: string|null
         * } $array */
        $array = $row->toArray();

        $tshirt = Tshirt::fromStored($array['tshirt']);

        return new EntryParticipant(
            $array['id'],
            $array['first_name'] ?? '',
            $array['last_name'] ?? '',
            $array['nickname'] ?? '',
            $array['patrol_name'] ?? '',
            $array['tie_code'],
            $this->toDateTimeOrNull($array['birth_date']) ?? DateTimeUtils::getDateTime(),
            EntryStatus::entryFromDatetime(
                $this->toDateTimeOrNull($array['entry_date']),
                $this->toDateTimeOrNull($array['leave_date']),
            ),
            (bool)$array['sfh_done'],
            $this->isSfhRequired($array['role'], $event),
            $tshirt->shape,
            $tshirt->size,
        );
    }

    private function isSfhRequired(?string $role, Event $event): bool
    {
        $participantRole = ParticipantRole::tryFrom((string)$role);
        if ($participantRole === null) {
            return false;
        }

        return $event->eventType->isDealRequired($participantRole, EventType::SLUG_SFH);
    }

    // the pgsql dibi driver casts datetime columns to DateTimeInterface, the sqlite driver
    // returns the raw stored string - normalize here so callers don't care which driver ran
    private function toDateTimeOrNull(DateTimeInterface|string|null $rawValue): ?DateTimeInterface
    {
        if ($rawValue instanceof DateTimeInterface) {
            return $rawValue;
        }

        if ($rawValue !== null && $rawValue !== '') {
            return DateTimeUtils::getDateTime($rawValue);
        }

        return null;
    }

    private function countEntryComing(
        Event $event,
        ?ParticipantRole $participantRole = null,
    ): int {
        $qb = $this->getQueryBuilderCountForPaidParticipants($event, $participantRole);
        $qb->where('participant.entry_date IS NULL');
        $qb->where('participant.leave_date IS NULL');

        /** @var string $countParticipants */
        $countParticipants = $qb->fetchSingle();

        // count patrol participants and merge
        $qb = $this->getQueryBuilderCountForPaidPatrolParticipants($event, $participantRole);
        $qb->where('participant.entry_date IS NULL');
        $qb->where('participant.leave_date IS NULL');

        /** @var string $countPatrolParticipants */
        $countPatrolParticipants = $qb->fetchSingle();

        return (int)$countParticipants + (int)$countPatrolParticipants;
    }

    private function countEntryArrived(
        Event $event,
        ?ParticipantRole $participantRole = null,
    ): int {
        $qb = $this->getQueryBuilderCountForPaidParticipants($event, $participantRole);
        $qb = $qb->where('participant.entry_date IS NOT NULL');
        $qb = $qb->where('participant.leave_date IS NULL');

        /** @var string $countParticipants */
        $countParticipants = $qb->fetchSingle();

        // count patrol participants and merge
        $qb = $this->getQueryBuilderCountForPaidPatrolParticipants($event, $participantRole);
        $qb->where('participant.entry_date IS NOT NULL');
        $qb->where('participant.leave_date IS NULL');

        /** @var string $countPatrolParticipants */
        $countPatrolParticipants = $qb->fetchSingle();

        return (int)$countParticipants + (int)$countPatrolParticipants;
    }

    private function countEntryLeave(
        Event $event,
        ?ParticipantRole $participantRole = null,
    ): int {
        $qb = $this->getQueryBuilderCountForPaidParticipants($event, $participantRole);
        $qb->where('participant.leave_date IS NOT NULL');

        /** @var string $countParticipants */
        $countParticipants = $qb->fetchSingle();

        // count patrol participants and merge
        $qb = $this->getQueryBuilderCountForPaidPatrolParticipants($event, $participantRole);
        $qb->where('participant.leave_date IS NOT NULL');

        /** @var string $countPatrolParticipants */
        $countPatrolParticipants = $qb->fetchSingle();

        return (int)$countParticipants + (int)$countPatrolParticipants;
    }

    private function getQueryBuilderCountForPaidParticipants(
        Event $event,
        ?ParticipantRole $participantRole = null,
    ): Fluent {
        $qb = $this->connection->select('COUNT(participant.id)')->from($this->getTable());
        $qb->join('user')->as('u')->on('u.id = participant.user_id');

        $qb->where('u.status = %s', UserStatus::Paid);
        $qb->where('u.event_id = %i', $event->id);

        if ($participantRole !== null) {
            $qb->where('participant.role = %s', $participantRole);
        }

        return $qb;
    }

    private function getQueryBuilderCountForPaidPatrolParticipants(
        Event $event,
        ?ParticipantRole $participantRole = null,
    ): Fluent {
        $qb = $this->connection->select('COUNT(participant.id)')->from($this->getTable());
        $qb->join('participant')->as('pl')->on('pl.id = participant.patrol_leader_id');
        $qb->join('user')->as('u')->on('u.id = pl.user_id');

        $qb->where('u.status = %s', UserStatus::Paid);
        $qb->where('u.event_id = %i', $event->id);

        if ($participantRole !== null) {
            $qb->where('participant.role = %s', $participantRole);
        }

        return $qb;
    }

    /**
     * @return array<string, int>
     */
    public function getDigestFoodStatistic(
        Event $event,
    ): array {
        // COUNT(*) needs an explicit alias: postgres names an unaliased aggregate column
        // "count" implicitly, sqlite does not, and fetchPairs() below needs the same name
        // on both drivers
        $qb = $this->connection
            ->select('participant.food_preferences as f, COUNT(*) as count')
            ->from($this->getTable());
        $qb->join('user')->as('u')->on('u.id = participant.user_id');

        $qb->where('u.role = %s', UserRole::Participant);
        $qb->where('u.status = %s', UserStatus::Paid);
        $qb->where('u.event_id = %i', $event->id);

        $qb->groupBy('participant.food_preferences');

        /** @var array<string,int> $rows */
        $rows = $qb->fetchPairs('f', 'count');

        // count patrol participants and merge
        $qb = $this->connection
            ->select('participant.food_preferences as f, COUNT(*) as count')
            ->from($this->getTable());
        $qb->join('participant')->as('pl')->on('pl.id = participant.patrol_leader_id');
        $qb->join('user')->as('u')->on('u.id = pl.user_id');

        $qb->where('u.role = %s', UserRole::Participant);
        $qb->where('u.status = %s', UserStatus::Paid);
        $qb->where('u.event_id = %i', $event->id);


        $qb->groupBy('participant.food_preferences');

        /** @var array<string,int> $rowsPp */
        $rowsPp = $qb->fetchPairs('f', 'count');

        // merge patrol participants into rest
        foreach ($rowsPp as $foodKey => $count) {
            if (array_key_exists($foodKey, $rows) === false) {
                $rows[$foodKey] = 0;
            }

            $rows[$foodKey] += $count;
        }

        return $rows;
    }
}
