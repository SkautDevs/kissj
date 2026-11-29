<?php

declare(strict_types=1);

namespace kissj\Participant\Admin;

use kissj\Participant\Patrol\PatrolLeader;
use kissj\Participant\Troop\TroopLeader;

readonly class SubcampAssignmentChange
{
    public function __construct(
        public int $rowNumber,
        public PatrolLeader|TroopLeader $leader,
        public ?string $oldSubcamp,
        public ?string $newSubcamp,
    ) {
    }
}
