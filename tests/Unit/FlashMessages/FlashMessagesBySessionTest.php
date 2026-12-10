<?php

declare(strict_types=1);

namespace Tests\Unit\FlashMessages;

use kissj\FlashMessages\FlashMessagesBySession;
use kissj\FlashMessages\MessageSeverity;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AppTestCase;

class FlashMessagesBySessionTest extends AppTestCase
{
    #[DataProvider('severities')]
    public function testAddFlashesTranslatedMessageWithSeverityType(MessageSeverity $severity, string $type): void
    {
        $app = $this->getTestApp();
        $flashMessages = $this->getService($app, FlashMessagesBySession::class);

        $flashMessages->add($severity, 'flash.error.transferFailed');

        self::assertSame(
            [['type' => $type, 'message' => $this->translate($app, 'flash.error.transferFailed')]],
            $flashMessages->dumpMessagesIntoArray(),
        );
    }

    /**
     * @return iterable<string, array{MessageSeverity, string}>
     */
    public static function severities(): iterable
    {
        yield 'info' => [MessageSeverity::Info, 'info'];
        yield 'success' => [MessageSeverity::Success, 'success'];
        yield 'warning' => [MessageSeverity::Warning, 'warning'];
        yield 'error' => [MessageSeverity::Error, 'error'];
    }
}
