<?php

declare(strict_types=1);

namespace kissj\Participant\Admin;

enum SubcampAssignmentProblemType: string
{
    case InvalidHeader = 'invalidHeader';
    case WrongCellCount = 'wrongCellCount';
    case InvalidId = 'invalidId';
    case UnknownId = 'unknownId';
    case DuplicateId = 'duplicateId';
    case UnknownSubcamp = 'unknownSubcamp';
}
