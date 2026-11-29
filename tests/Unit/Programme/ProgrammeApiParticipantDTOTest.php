<?php

declare(strict_types=1);

namespace Tests\Unit\Programme;

use kissj\Programme\DTO\ProgrammeApiParticipantDTO;
use PHPUnit\Framework\TestCase;

class ProgrammeApiParticipantDTOTest extends TestCase
{
    public function testParticipantWithoutARoleCarriesNull(): void
    {
        self::assertSame(
            '{"id":7,"nickname":"Vlk","role":null,"subcamp":null}',
            json_encode(new ProgrammeApiParticipantDTO(7, 'Vlk', null, null), JSON_THROW_ON_ERROR),
        );
    }

}
