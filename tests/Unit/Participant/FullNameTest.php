<?php

declare(strict_types=1);

namespace Tests\Unit\Participant;

use kissj\Participant\Ist\Ist;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FullNameTest extends TestCase
{
    #[DataProvider('names')]
    public function testFullNameHasNoStrayBlank(
        ?string $firstName,
        ?string $lastName,
        ?string $nickname,
        string $expected,
    ): void {
        $participant = new Ist();
        $participant->firstName = $firstName;
        $participant->lastName = $lastName;
        $participant->nickname = $nickname;

        self::assertSame($expected, $participant->getFullName());
        self::assertSame($expected !== '', $participant->isFullNameNotEmpty());
    }

    /**
     * @return array<string, array{?string, ?string, ?string, string}>
     */
    public static function names(): array
    {
        return [
            'all names' => ['Petr', 'Novák', 'Bobr', 'Petr Novák - Bobr'],
            'no nickname' => ['Petr', 'Novák', null, 'Petr Novák'],
            'first name only' => ['Petr', null, null, 'Petr'],
            'last name only' => [null, 'Novák', null, 'Novák'],
            'nickname only' => [null, null, 'Bobr', 'Bobr'],
            'first name and nickname' => ['Petr', null, 'Bobr', 'Petr - Bobr'],
            'last name and nickname' => [null, 'Novák', 'Bobr', 'Novák - Bobr'],
            'no name' => [null, null, null, ''],
            'blank names' => ['', ' ', ' ', ''],
        ];
    }
}
