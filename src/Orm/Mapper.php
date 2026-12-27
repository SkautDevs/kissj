<?php

declare(strict_types=1);

namespace kissj\Orm;

use kissj\ApiClient\ApiClient;
use kissj\BankPayment\BankPayment;
use kissj\Deal\Deal;
use kissj\Device\DeviceLoginToken;
use kissj\Device\DevicePairing;
use kissj\Device\DevicePairingAttempt;
use kissj\Device\DeviceSession;
use kissj\Event\Event;
use kissj\Order\ParticipantOrder;
use kissj\Order\ParticipantOrderLine;
use kissj\Participant\Guest\Guest;
use kissj\Participant\Ist\Ist;
use kissj\Participant\OrganizingTeam\OrganizingTeam;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRole;
use kissj\Participant\Patrol\PatrolLeader;
use kissj\Participant\Patrol\PatrolParticipant;
use kissj\Participant\TechnicalTeam\TechnicalTeamLeader;
use kissj\Participant\TechnicalTeam\TechnicalTeamParticipant;
use kissj\Participant\Troop\TroopLeader;
use kissj\Participant\Troop\TroopParticipant;
use kissj\Payment\Payment;
use kissj\Programme\Image\ProgrammeImage;
use kissj\Programme\Place\ProgrammePlace;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeEnrolment;
use kissj\Programme\ProgrammeSection;
use kissj\User\LoginToken;
use kissj\User\User;
use LeanMapper\Caller;
use LeanMapper\Exception\InvalidStateException;
use LeanMapper\Fluent;
use LeanMapper\IMapper;
use LeanMapper\ImplicitFilters;
use LeanMapper\Row;

class Mapper implements IMapper
{
    protected string $defaultEntityNamespace = 'kissj';
    protected string $relationshipTableGlue = '_';

    public function getPrimaryKey(string $table): string
    {
        return 'id';
    }

    public function getTable(string $entityClass): string
    {
        $participantVariants = [
            PatrolLeader::class,
            PatrolParticipant::class,
            TroopLeader::class,
            TroopParticipant::class,
            Ist::class,
            Guest::class,
            OrganizingTeam::class,
            TechnicalTeamLeader::class,
            TechnicalTeamParticipant::class,
        ];
        if (in_array($entityClass, $participantVariants, true)) {
            $entityClass = Participant::class;
        }

        return $this->toUnderScore($this->trimNamespace($entityClass));
    }

    public function getEntityClass(string $table, ?Row $row = null): string
    {
        switch ($table) {
            case 'user':
                return User::class;

            case 'logintoken':
                return LoginToken::class;

            case 'payment':
                return Payment::class;

            case 'bankpayment':
                return BankPayment::class;

            case 'event':
                return Event::class;

            case 'participant':
                if ($row === null) {
                    return Participant::class;
                }

                /** @var array{role: string, id: int|string} $rowData */
                $rowData = $row->getData();

                return match ($rowData['role']) {
                    ParticipantRole::PatrolLeader->value => PatrolLeader::class,
                    ParticipantRole::PatrolParticipant->value => PatrolParticipant::class,
                    ParticipantRole::TroopLeader->value => TroopLeader::class,
                    ParticipantRole::TroopParticipant->value => TroopParticipant::class,
                    ParticipantRole::Ist->value => Ist::class,
                    ParticipantRole::Guest->value => Guest::class,
                    ParticipantRole::OrganizingTeam->value => OrganizingTeam::class,
                    ParticipantRole::TechnicalTeamLeader->value => TechnicalTeamLeader::class,
                    ParticipantRole::TechnicalTeamParticipant->value => TechnicalTeamParticipant::class,
                    default => throw new \UnexpectedValueException('Got unknown Participant role: '
                        . $rowData['role'] . ' for Participant with ID: ' . $rowData['id']),
                };

            case 'deal':
                return Deal::class;

            case 'programme':
                return Programme::class;

            case 'programme_enrolment':
                return ProgrammeEnrolment::class;

            case 'programme_section':
                return ProgrammeSection::class;

            case 'programme_place':
                return ProgrammePlace::class;

            case 'programme_image':
                return ProgrammeImage::class;

            case 'device_pairing':
                return DevicePairing::class;

            case 'device_session':
                return DeviceSession::class;

            case 'device_login_token':
                return DeviceLoginToken::class;

            case 'device_pairing_attempt':
                return DevicePairingAttempt::class;

            case 'api_client':
                return ApiClient::class;

            case 'participant_order':
                return ParticipantOrder::class;

            case 'participant_order_line':
                return ParticipantOrderLine::class;

            default:
                throw new \UnexpectedValueException('Got unknown table name: ' . $table);
        }
    }

    public function getColumn(string $entityClass, string $field): string
    {
        return $this->toUnderScore($field);
    }

    public function getEntityField(string $table, string $column): string
    {
        return $this->toCamelCase($column);
    }

    public function getRelationshipTable(string $sourceTable, string $targetTable): string
    {
        return $sourceTable . $this->relationshipTableGlue . $targetTable;
    }

    public function getRelationshipColumn(
        string $sourceTable,
        string $targetTable,
        ?string $relationshipName = null,
    ): string {
        return $targetTable . '_' . $this->getPrimaryKey($targetTable);
    }

    public function getTableByRepositoryClass(string $repositoryClass): string
    {
        $matches = [];
        $match = preg_match('#([a-z0-9]+)repository$#i', $repositoryClass, $matches);
        if ($match === false || isset($matches[1]) === false) {
            throw new InvalidStateException('Cannot determine table name.');
        }

        return strtolower($matches[1]);
    }

    /**
     * @return array{}|ImplicitFilters
     */
    public function getImplicitFilters(string $entityClass, ?Caller $caller = null): array|ImplicitFilters
    {
        if (
            is_subclass_of($entityClass, SoftDeletable::class) === false
            || $caller?->isRepository() !== true
        ) {
            return [];
        }

        return new ImplicitFilters([
            fn (Fluent $statement): Fluent => $statement->where('%n.deleted_at IS NULL', $this->getTable($entityClass)),
        ]);
    }

    protected function trimNamespace(string $class): string
    {
        $pieces = explode('\\', $class);

        return end($pieces);
    }

    protected function toUnderScore(string $string): string
    {
        $pregReplaced = preg_replace_callback(
            '#(?<=.)([A-Z])#',
            fn (array $m): string => '_' . strtolower($m[1]),
            $string,
        );
        if ($pregReplaced === null) {
            throw new \RuntimeException('preg_replace_callback failed');
        }

        return lcfirst($pregReplaced);
    }

    protected function toCamelCase(string $string): string
    {
        $pregReplaced = preg_replace_callback('#_(.)#', fn (array $m): string => strtoupper($m[1]), $string);
        if ($pregReplaced === null) {
            throw new \RuntimeException('preg_replace_callback failed');
        }

        return $pregReplaced;
    }

    /**
     * @inheritDoc
     */
    public function convertToRowData(string $table, array $values): array
    {
        return $values;
    }

    /**
     * @inheritDoc
     */
    public function convertFromRowData(string $table, array $data): array
    {
        return $data;
    }
}
