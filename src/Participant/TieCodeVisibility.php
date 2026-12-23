<?php

declare(strict_types=1);

namespace kissj\Participant;

use kissj\Participant\Ist\Ist;
use kissj\Participant\TechnicalTeam\TechnicalTeamLeader;
use kissj\Participant\Troop\TroopLeader;
use kissj\Participant\Troop\TroopParticipant;
use kissj\User\UserStatus;

readonly class TieCodeVisibility
{
    public function isShownTo(Participant $participant): bool
    {
        // a member registered by its leader has no dashboard that could show the code
        if ($participant->hasOwnUser() === false) {
            return false;
        }

        return (
            $participant instanceof TroopLeader
            && $participant->getUserButNotNull()->status === UserStatus::Open
        ) || (
            // TroopLeader TieCode is also used for pairing with some external services,
            // so they have to be able to access it in paid status
            $participant instanceof TroopLeader
            && $participant->getUserButNotNull()->status === UserStatus::Paid
        ) || (
            $participant instanceof TroopParticipant && $participant->troopLeader === null
        ) || (
            // a tied TroopParticipant can never be a recipient (PaymentTransferService::recipientHasTroop)
            $participant->getUserButNotNull()->event->getEventType()->isOwnerTicketTransferAllowed()
            && $participant->getUserButNotNull()->status === UserStatus::Approved
            && $participant instanceof TroopParticipant === false
            && $participant instanceof TechnicalTeamLeader === false
        ) || (
            $participant instanceof Ist
            && $participant->getUserButNotNull()->event->getEventType()->isTieCodeShownToIst()
        );
    }
}
