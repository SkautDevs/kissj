<?php

declare(strict_types=1);

namespace kissj\Programme;

use kissj\Order\Price;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRole;
use kissj\Participant\Patrol\PatrolLeader;
use kissj\Participant\Patrol\PatrolParticipant;
use kissj\Participant\TechnicalTeam\TechnicalTeamLeader;
use kissj\Participant\TechnicalTeam\TechnicalTeamParticipant;

readonly class ProgrammePricing
{
    public function getPrice(Programme $programme, Participant $participant): Price
    {
        if ($this->canCost($programme) === false) {
            return new Price(0, 0, 0);
        }

        return $this->createPrice($programme, $participant, $this->countMembers($participant));
    }

    /**
     * @param list<Programme> $programmes
     * @return array<int, Price> programme id => price
     */
    public function getPrices(array $programmes, Participant $participant): array
    {
        $memberCount = $this->countMembers($participant);

        $prices = [];
        foreach ($programmes as $programme) {
            $prices[$programme->id] = $this->canCost($programme)
                ? $this->createPrice($programme, $participant, $memberCount)
                : new Price(0, 0, 0);
        }

        return $prices;
    }

    public function isPaid(Programme $programme): bool
    {
        return $this->canCost($programme) && array_any(
            $programme->roles,
            fn (ParticipantRole $role): bool => $this->getRolePrice($programme, $role) > 0,
        );
    }

    private function createPrice(Programme $programme, Participant $participant, int $memberCount): Price
    {
        $rolePrice = $this->getRolePrice($programme, $participant->role);

        return match (true) {
            $participant instanceof PatrolLeader => new Price(
                $rolePrice,
                $this->getRolePrice($programme, ParticipantRole::PatrolParticipant),
                $memberCount,
            ),
            $participant instanceof TechnicalTeamLeader => new Price(
                $rolePrice,
                $this->getRolePrice($programme, ParticipantRole::TechnicalTeamParticipant),
                $memberCount,
            ),
            $participant instanceof PatrolParticipant,
            $participant instanceof TechnicalTeamParticipant => new Price(0, $rolePrice, $memberCount),
            default => new Price($rolePrice, 0, 0),
        };
    }

    private function countMembers(Participant $participant): int
    {
        return match (true) {
            $participant instanceof PatrolLeader => $participant->getPatrolParticipantsCount(),
            $participant instanceof TechnicalTeamLeader => $participant->getTechnicalTeamParticipantsCount(),
            $participant instanceof PatrolParticipant,
            $participant instanceof TechnicalTeamParticipant => 1,
            default => 0,
        };
    }

    private function canCost(Programme $programme): bool
    {
        return $programme->isAutoenrolled === false && $programme->event->eventType->isPaidProgrammesAllowed();
    }

    private function getRolePrice(Programme $programme, ?ParticipantRole $role): int
    {
        if ($role === null || $programme->isForRole($role) === false) {
            return 0;
        }

        return $programme->prices[$role->value] ?? 0;
    }
}
