<?php

declare(strict_types=1);

namespace kissj\Participant;

use kissj\Participant\Patrol\PatrolLeader;
use kissj\Participant\Patrol\PatrolParticipant;
use kissj\Participant\TechnicalTeam\TechnicalTeamLeader;
use kissj\Participant\TechnicalTeam\TechnicalTeamParticipant;
use kissj\User\UserStatus;

readonly class CancellationPolicy
{
    // members of a patrol and of a technical team share the user of their leader,
    // so cancelling one of them would cancel the whole group
    public function findCancelRefusal(Participant $participant): ?ParticipantRefusal
    {
        return match (true) {
            $participant instanceof PatrolLeader => ParticipantRefusal::CancelPatrolLeader,
            $participant instanceof PatrolParticipant => ParticipantRefusal::CancelPatrolParticipant,
            $participant instanceof TechnicalTeamLeader => ParticipantRefusal::CancelTechnicalTeamLeader,
            $participant instanceof TechnicalTeamParticipant => ParticipantRefusal::CancelTechnicalTeamParticipant,
            default => null,
        };
    }

    // a member is deliberately not refused: uncancelling one is the way an admin restores
    // a whole group that was cancelled by accident
    public function findUncancelRefusal(Participant $participant): ?ParticipantRefusal
    {
        return match (true) {
            $participant->getUserButNotNull()->status !== UserStatus::Cancelled => ParticipantRefusal::NotCancelled,
            $participant instanceof PatrolLeader => ParticipantRefusal::CancelPatrolLeader,
            $participant instanceof TechnicalTeamLeader => ParticipantRefusal::CancelTechnicalTeamLeader,
            default => null,
        };
    }
}
