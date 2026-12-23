<?php

declare(strict_types=1);

namespace kissj\Settings;

use kissj\Participant\Participant;
use kissj\Participant\Patrol\PatrolLeader;
use kissj\Participant\Patrol\PatrolParticipant;
use kissj\Participant\TechnicalTeam\TechnicalTeamLeader;
use kissj\Participant\TechnicalTeam\TechnicalTeamParticipant;
use kissj\Participant\TieCodeVisibility;
use kissj\Participant\Troop\TroopLeader;
use kissj\Participant\Troop\TroopParticipant;
use Twig\Extension\AbstractExtension;
use Twig\TwigTest;

class TwigExtension extends AbstractExtension
{
    public function __construct(
        private readonly TieCodeVisibility $tieCodeVisibility,
    ) {
    }

    /**
     * @return list<TwigTest>
     */
    public function getTests(): array
    {
        return [
            new TwigTest(
                'PatrolLeader',
                fn (Participant $participant): bool => $participant instanceof PatrolLeader,
            ),
            new TwigTest(
                'PatrolParticipant',
                fn (Participant $participant): bool => $participant instanceof PatrolParticipant,
            ),
            new TwigTest(
                'TroopLeader',
                fn (Participant $participant): bool => $participant instanceof TroopLeader,
            ),
            new TwigTest(
                'TroopParticipant',
                fn (Participant $participant): bool => $participant instanceof TroopParticipant,
            ),
            new TwigTest(
                'TechnicalTeamLeader',
                fn (Participant $participant): bool => $participant instanceof TechnicalTeamLeader,
            ),
            new TwigTest(
                'TechnicalTeamParticipant',
                fn (Participant $participant): bool => $participant instanceof TechnicalTeamParticipant,
            ),
            new TwigTest(
                'Leader',
                fn (Participant $participant): bool => $participant instanceof PatrolLeader
                    || $participant instanceof TroopLeader
                    || $participant instanceof TechnicalTeamLeader,
            ),
            new TwigTest(
                'Troop',
                fn (Participant $participant): bool => $participant instanceof TroopLeader
                    || $participant instanceof TroopParticipant,
            ),
            new TwigTest(
                'hasUser',
                fn (Participant $participant): bool => $participant->hasOwnUser(),
            ),
            new TwigTest(
                'eligibleForShowTieCode',
                $this->tieCodeVisibility->isShownTo(...),
            ),
        ];
    }
}
