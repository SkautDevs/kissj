<?php

declare(strict_types=1);

namespace kissj\Participant\Troop;

use kissj\Participant\Participant;

/**
 * @property string|null        $patrolName
 * @property TroopParticipant[] $troopParticipants m:belongsToMany(patrol_leader_id:participant)
 */
class TroopLeader extends Participant
{
    public function getTroopParticipantsCount(): int
    {
        // TODO optimize to not getting entities and count rows instead + use in app
        return count($this->troopParticipants);
    }

    #[\Override]
    public function getGroupSubcamp(): ?string
    {
        return $this->subcamp;
    }
}
