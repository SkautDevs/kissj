<?php

declare(strict_types=1);

namespace kissj\Middleware;

use kissj\Authorization\AccessRefusal;
use kissj\Participant\ParticipantRole;

class TroopLeadersOnlyMiddleware extends AbstractRoleOnlyMiddleware
{
    protected function getRole(): ParticipantRole
    {
        return ParticipantRole::TroopLeader;
    }

    protected function getRefusalReason(): AccessRefusal
    {
        return AccessRefusal::TroopLeaderOnly;
    }
}
