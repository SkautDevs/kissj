<?php

declare(strict_types=1);

namespace Tests\Functional;

use Tests\AppTestCase;
use Whoops\Run;

class AppTestCaseWhoopsCleanupTest extends AppTestCase
{
    public function testTearDownEmptiesEveryWhoopsRunThatItsShutdownFunctionKeepsAlive(): void
    {
        $app = $this->getTestApp();
        $app->handle($this->createRequest('/v2/event/test-event-slug/login'));
        $firstRun = $this->getCurrentWhoopsRun();
        $app->handle($this->createRequest('/v2/event/test-event-slug/login'));
        $secondRun = $this->getCurrentWhoopsRun();
        self::assertNotSame($firstRun, $secondRun);
        self::assertNotSame([], $firstRun->getHandlers());
        self::assertNotSame([], $secondRun->getHandlers());

        $this->tearDown();

        self::assertSame([], $firstRun->getHandlers());
        self::assertSame([], $secondRun->getHandlers());
    }

    private function getCurrentWhoopsRun(): Run
    {
        $currentErrorHandler = set_error_handler(static fn () => false);
        restore_error_handler();
        self::assertIsArray($currentErrorHandler);
        $run = $currentErrorHandler[0];
        self::assertInstanceOf(Run::class, $run);

        return $run;
    }
}
