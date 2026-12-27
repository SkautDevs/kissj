<?php

declare(strict_types=1);

namespace kissj\Programme\Import;

use DateTimeImmutable;
use DateTimeZone;
use kissj\Application\DateTimeUtils;
use kissj\Participant\ParticipantRole;
use kissj\Programme\Place\ProgrammePlace;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeData;
use kissj\Programme\ProgrammeSection;

readonly class ProgrammeListRow
{
    public const array HEADER = [
        'id', 'name', 'description', 'section', 'place', 'start', 'end', 'capacity', 'isAutoenrolled', 'roles',
        'subcamps',
    ];

    private const string CELL_DATE_FORMAT = 'Y-m-d H:i';

    /**
     * @param list<ParticipantRole> $roles
     * @param list<string> $subcamps
     */
    public function __construct(
        public ?int $id,
        public string $name,
        public string $description,
        public ProgrammeSection $section,
        public string $placeName,
        public DateTimeImmutable $start,
        public DateTimeImmutable $end,
        public ?int $capacity,
        public bool $isAutoenrolled,
        public array $roles,
        public array $subcamps,
    ) {
    }

    /**
     * @param list<string> $subcampOrder
     */
    public static function fromProgramme(Programme $programme, array $subcampOrder): self
    {
        return new self(
            $programme->id,
            trim($programme->name),
            trim(str_replace(["\r\n", "\r"], "\n", $programme->description)),
            $programme->section,
            trim($programme->getPlaceName()),
            DateTimeImmutable::createFromInterface($programme->start),
            DateTimeImmutable::createFromInterface($programme->end),
            $programme->capacity,
            $programme->isAutoenrolled,
            self::canonicalRoles($programme->roles),
            self::canonicalSubcamps($programme->subcamps, $subcampOrder),
        );
    }

    /**
     * @param array<string, int> $prices
     */
    public function toProgrammeData(?ProgrammePlace $place, array $prices): ProgrammeData
    {
        return new ProgrammeData(
            $this->name,
            $this->description,
            $this->start,
            $this->end,
            $this->capacity,
            $this->isAutoenrolled,
            $this->roles,
            $this->subcamps,
            $this->section,
            $place,
            $prices,
        );
    }

    /**
     * @return list<string>
     */
    public function toCells(): array
    {
        return [
            $this->id === null ? '' : (string)$this->id,
            $this->name,
            $this->description,
            trim($this->section->name),
            $this->placeName,
            $this->formatInEventTimezone($this->start),
            $this->formatInEventTimezone($this->end),
            (string)$this->capacity,
            $this->isAutoenrolled ? '1' : '0',
            implode(',', array_map(static fn (ParticipantRole $role): string => $role->value, $this->roles)),
            implode(',', $this->subcamps),
        ];
    }

    /**
     * @return list<ProgrammeImportChange>
     */
    public function changesFrom(self $stored): array
    {
        $newCells = $this->toCells();
        $oldCells = $stored->toCells();

        return array_values(array_map(
            static fn (int $index): ProgrammeImportChange => new ProgrammeImportChange(
                self::HEADER[$index],
                $oldCells[$index],
                $newCells[$index],
            ),
            array_filter(
                range(1, count(self::HEADER) - 1),
                static fn (int $index): bool => $newCells[$index] !== $oldCells[$index],
            ),
        ));
    }

    public function keepingStoredTimes(self $stored): self
    {
        return new self(
            $this->id,
            $this->name,
            $this->description,
            $this->section,
            $this->placeName,
            $this->formatInEventTimezone($this->start) === $this->formatInEventTimezone($stored->start)
                ? $stored->start
                : $this->start,
            $this->formatInEventTimezone($this->end) === $this->formatInEventTimezone($stored->end)
                ? $stored->end
                : $this->end,
            $this->capacity,
            $this->isAutoenrolled,
            $this->roles,
            $this->subcamps,
        );
    }

    public function isSameProgrammeAs(self $other): bool
    {
        return $this->name === $other->name
            && $this->section->id === $other->section->id
            && $this->placeName === $other->placeName
            && $this->subcamps === $other->subcamps
            && $this->formatInEventTimezone($this->start) === $this->formatInEventTimezone($other->start)
            && $this->formatInEventTimezone($this->end) === $this->formatInEventTimezone($other->end);
    }

    private function formatInEventTimezone(DateTimeImmutable $dateTime): string
    {
        return $dateTime->setTimezone(new DateTimeZone(DateTimeUtils::TIMEZONE))->format(self::CELL_DATE_FORMAT);
    }

    /**
     * @param list<ParticipantRole> $roles
     * @return list<ParticipantRole>
     */
    public static function canonicalRoles(array $roles): array
    {
        return array_values(array_filter(
            ParticipantRole::all(),
            static fn (ParticipantRole $role): bool => in_array($role, $roles, true),
        ));
    }

    /**
     * @param list<string> $subcamps
     * @param list<string> $subcampOrder
     * @return list<string>
     */
    public static function canonicalSubcamps(array $subcamps, array $subcampOrder): array
    {
        return [
            ...array_values(array_intersect($subcampOrder, $subcamps)),
            ...array_values(array_diff($subcamps, $subcampOrder)),
        ];
    }
}
