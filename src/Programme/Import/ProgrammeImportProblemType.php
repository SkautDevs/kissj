<?php

declare(strict_types=1);

namespace kissj\Programme\Import;

enum ProgrammeImportProblemType: string
{
    case InvalidHeader = 'invalidHeader';
    case WrongCellCount = 'wrongCellCount';
    case InvalidId = 'invalidId';
    case UnknownId = 'unknownId';
    case DuplicateId = 'duplicateId';
    case MissingName = 'missingName';
    case UnknownSection = 'unknownSection';
    case AmbiguousSection = 'ambiguousSection';
    case InvalidStart = 'invalidStart';
    case InvalidEnd = 'invalidEnd';
    case EndNotAfterStart = 'endNotAfterStart';
    case InvalidCapacity = 'invalidCapacity';
    case InvalidAutoenrolled = 'invalidAutoenrolled';
    case UnknownRole = 'unknownRole';
    case UnknownSubcamp = 'unknownSubcamp';
    case AlreadyExists = 'alreadyExists';
    case DuplicateInPaste = 'duplicateInPaste';
}
