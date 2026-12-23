<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Participant\EntryCodeVisibility;
use kissj\User\UserStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AppTestCase;

class EntryCodeVisibilityTest extends AppTestCase
{
    #[DataProvider('participants')]
    public function testEntryCodeIsShownToTheRightParticipants(
        string $eventType,
        UserStatus $status,
        bool $isShown,
    ): void {
        $app = $this->getTestApp();
        $event = $this->getTypedTestEvent($app, $eventType, 'entry-code-' . $eventType);
        $participant = $this->createParticipantWithStatus($app, 'ist', $event, $status);

        self::assertSame(
            $isShown,
            $this->getService($app, EntryCodeVisibility::class)
                ->isShownTo($this->getFreshParticipant($app, $participant)),
        );
    }

    /**
     * @return array<string, array{string, UserStatus, bool}>
     */
    public static function participants(): array
    {
        return [
            'open' => ['default', UserStatus::Open, false],
            'closed' => ['default', UserStatus::Closed, false],
            'approved' => ['default', UserStatus::Approved, false],
            'paid' => ['default', UserStatus::Paid, true],
            'cancelled' => ['default', UserStatus::Cancelled, false],
            'paid on an event that does not show it' => ['korbo', UserStatus::Paid, false],
        ];
    }

    public function testEntryCodeIsShownToAPaidMemberWithoutItsOwnUser(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTypedTestEvent($app, 'default', 'entry-code-default');
        $member = $this->createPatrolMemberOnEvent($app, $event, 'Vlk');

        self::assertTrue(
            $this->getService($app, EntryCodeVisibility::class)->isShownTo($this->getFreshParticipant($app, $member)),
        );
    }
}
