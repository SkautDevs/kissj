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
        if ($programme->isAutoenrolled || $programme->event->eventType->isPaidProgrammesAllowed() === false) {
            return new Price(0, 0, 0);
        }

        $rolePrice = $this->getRolePrice($programme, $participant->role);

        return match (true) {
            $participant instanceof PatrolLeader => new Price(
                $rolePrice,
                $this->getRolePrice($programme, ParticipantRole::PatrolParticipant),
                $participant->getPatrolParticipantsCount(),
            ),
            $participant instanceof TechnicalTeamLeader => new Price(
                $rolePrice,
                $this->getRolePrice($programme, ParticipantRole::TechnicalTeamParticipant),
                $participant->getTechnicalTeamParticipantsCount(),
            ),
            $participant instanceof PatrolParticipant,
            $participant instanceof TechnicalTeamParticipant => new Price(0, $rolePrice, 1),
            default => new Price($rolePrice, 0, 0),
        };
    }

    private function getRolePrice(Programme $programme, ?ParticipantRole $role): int
    {
        if ($role === null || $programme->isForRole($role) === false) {
            return 0;
        }

        return $programme->prices[$role->value] ?? 0;
    }
}
