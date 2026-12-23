<?php

declare(strict_types=1);

namespace kissj\Participant;

use kissj\User\UserStatus;

readonly class EntryCodeVisibility
{
    public function isShownTo(Participant $participant): bool
    {
        $user = $participant->getUserButNotNull();

        return $user->status === UserStatus::Paid
            && $user->event->getEventType()->showParticipantInfoInMail();
    }
}
