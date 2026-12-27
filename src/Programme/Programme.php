<?php

declare(strict_types=1);

namespace kissj\Programme;

use DateTimeInterface;
use kissj\Event\Event;
use kissj\Orm\EntityDatetime;
use kissj\Orm\SoftDeletable;
use kissj\Participant\ParticipantRole;
use kissj\Programme\Place\ProgrammePlace;

/**
 * @property         int                    $id
 * @property         string                 $name
 * @property         string                 $description
 * @property         DateTimeInterface      $start m:passThru(dateFromString|dateToString)
 * @property         DateTimeInterface      $end m:passThru(dateFromString|dateToString)
 * @property         int|null               $capacity
 * @property         bool                   $isAutoenrolled
 * @property         array                  $roles m:passThru(rolesFromString|rolesToString)
 * @phpstan-property list<ParticipantRole>  $roles
 * @property         array                  $subcamps m:passThru(subcampsFromString|subcampsToString)
 * @phpstan-property list<string>           $subcamps
 * @property         array                  $prices m:passThru(pricesFromString|pricesToString)
 * @phpstan-property array<string, int>     $prices
 * @property         ProgrammeSection       $section m:hasOne(section_id)
 * @property         ProgrammePlace|null    $programmePlace m:hasOne(place_id)
 * @property         DateTimeInterface|null $deletedAt m:passThru(dateFromString|dateToString)
 * @property         Event                  $event m:hasOne
 */
class Programme extends EntityDatetime implements SoftDeletable
{
    public const int MAX_PRICE = 99999;

    private const string VALUES_DELIMITER = ',';

    public function hasStarted(DateTimeInterface $now): bool
    {
        return $this->start <= $now;
    }

    public function overlapsWith(self $other): bool
    {
        return $this->start < $other->end && $other->start < $this->end;
    }

    public function takesEnrolment(): bool
    {
        return $this->isAutoenrolled === false && $this->capacity !== null;
    }

    public function isOpen(): bool
    {
        return $this->isAutoenrolled === false && $this->capacity === null;
    }

    public function conflictsWith(self $other): bool
    {
        return $this->takesEnrolment()
            && $other->takesEnrolment()
            && $this->overlapsWith($other);
    }

    /**
     * @param list<string> $roleValues
     */
    public static function encodeRoleValues(array $roleValues): string
    {
        return self::encodeValues($roleValues);
    }

    /**
     * @return list<ParticipantRole>
     */
    protected function rolesFromString(string $roles): array
    {
        return array_map(ParticipantRole::from(...), self::decodeValues($roles));
    }

    /**
     * @param list<ParticipantRole> $roles
     */
    protected function rolesToString(array $roles): string
    {
        return self::encodeRoleValues(array_map(static fn (ParticipantRole $role): string => $role->value, $roles));
    }

    public function isForRole(ParticipantRole $role): bool
    {
        return in_array($role, $this->roles, true);
    }

    /**
     * @return list<string>
     */
    protected function subcampsFromString(string $subcamps): array
    {
        return self::decodeValues($subcamps);
    }

    /**
     * @param list<string> $subcamps
     */
    protected function subcampsToString(array $subcamps): string
    {
        return self::encodeValues($subcamps);
    }

    public function isForSubcamp(?string $subcamp): bool
    {
        return $this->subcamps === []
            || ($subcamp !== null && in_array($subcamp, $this->subcamps, true));
    }

    /**
     * @return array<string, int>
     */
    protected function pricesFromString(string $prices): array
    {
        if ($prices === '') {
            return [];
        }

        /** @var array<string, int> $decoded */
        $decoded = json_decode($prices, true, flags: JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /**
     * @param array<string, int> $prices
     */
    protected function pricesToString(array $prices): string
    {
        return $prices === [] ? '' : json_encode($prices, JSON_THROW_ON_ERROR);
    }

    public function getPlaceName(): string
    {
        return $this->programmePlace === null ? '' : $this->programmePlace->name;
    }

    /**
     * @param list<string> $values
     */
    private static function encodeValues(array $values): string
    {
        if ($values === []) {
            return '';
        }

        return self::VALUES_DELIMITER . implode(self::VALUES_DELIMITER, $values) . self::VALUES_DELIMITER;
    }

    /**
     * @return list<string>
     */
    private static function decodeValues(string $encoded): array
    {
        return array_values(array_filter(
            explode(self::VALUES_DELIMITER, $encoded),
            static fn (string $value): bool => $value !== '',
        ));
    }
}
