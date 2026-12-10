<?php

declare(strict_types=1);

namespace Tests\Unit\Authorization;

use kissj\Authorization\RefusalException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\TestRefusal;

class RefusalExceptionTest extends TestCase
{
    public function testCarriesReasonParametersAndCodeAsMessage(): void
    {
        $exception = new RefusalException(TestRefusal::RoleChanged, ['%role%' => 'IST']);

        self::assertSame(TestRefusal::RoleChanged, $exception->refusal->reason);
        self::assertSame(['%role%' => 'IST'], $exception->refusal->translationParams);
        self::assertSame('roleChanged', $exception->getMessage());
    }

    public function testIsNotRuntimeException(): void
    {
        self::assertNotContains(RuntimeException::class, class_parents(new RefusalException(TestRefusal::Blocked)));
    }
}
