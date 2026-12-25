<?php

declare(strict_types=1);

namespace Tests\Unit\Programme;

use kissj\Programme\DTO\ProgrammeApiDealDTO;
use kissj\Programme\DTO\ProgrammeApiGroupDTO;
use kissj\Programme\DTO\ProgrammeApiParticipantDTO;
use PHPUnit\Framework\TestCase;

class ProgrammeApiParticipantDTOTest extends TestCase
{
    public function testParticipantWithoutARoleCarriesNull(): void
    {
        self::assertSame(
            '{"id":7,"nickname":"Vlk","role":null,"subcamp":null,"status":"open","personalCode":null,'
            . '"entryCode":null,"group":null,"deals":[]}',
            json_encode(
                new ProgrammeApiParticipantDTO(7, 'Vlk', null, null, 'open', null, null, null, []),
                JSON_THROW_ON_ERROR,
            ),
        );
    }

    public function testParticipantCarriesItsRegistration(): void
    {
        self::assertSame(
            '{"id":7,"nickname":"Vlk","role":"tp","subcamp":"orange","status":"paid","personalCode":"ABCDEF",'
            . '"entryCode":"entry","group":{"kind":"troop","name":"Troop","leaderName":"Leader",'
            . '"leaderPhone":"+420777123456"},'
            . '"deals":[{"slug":"sfh","name":"Training","isDone":false,"url":"link"},'
            . '{"slug":"form","name":"Form","isDone":true,"url":null}]}',
            json_encode(
                new ProgrammeApiParticipantDTO(
                    7,
                    'Vlk',
                    'tp',
                    'orange',
                    'paid',
                    'ABCDEF',
                    'entry',
                    new ProgrammeApiGroupDTO('troop', 'Troop', 'Leader', '+420777123456'),
                    [
                        new ProgrammeApiDealDTO('sfh', 'Training', false, 'link'),
                        new ProgrammeApiDealDTO('form', 'Form', true, null),
                    ],
                ),
                JSON_THROW_ON_ERROR,
            ),
        );
    }
}
