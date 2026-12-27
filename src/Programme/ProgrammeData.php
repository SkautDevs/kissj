<?php

declare(strict_types=1);

namespace kissj\Programme;

use DateTimeImmutable;
use kissj\Participant\ParticipantRole;
use kissj\Programme\Place\ProgrammePlace;

readonly class ProgrammeData
{
    /**
     * @param list<ParticipantRole> $roles
     * @param list<string> $subcamps
     * @param array<string, int> $prices
     */
    public function __construct(
        public string $name,
        public string $description,
        public DateTimeImmutable $start,
        public DateTimeImmutable $end,
        public ?int $capacity,
        public bool $isAutoenrolled,
        public array $roles,
        public array $subcamps,
        public ProgrammeSection $section,
        public ?ProgrammePlace $place,
        public array $prices,
    ) {
    }

    /**
     * @return array<string, int> role => price, only prices somebody can pay
     */
    public function getUsablePrices(): array
    {
        if ($this->isAutoenrolled) {
            return [];
        }

        $roleValues = array_map(static fn (ParticipantRole $role): string => $role->value, $this->roles);

        return array_filter(
            $this->prices,
            static fn (int $price, string $roleValue): bool => $price > 0 && in_array($roleValue, $roleValues, true),
            ARRAY_FILTER_USE_BOTH,
        );
    }
}
