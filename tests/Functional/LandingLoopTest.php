<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\User\UserRole;
use kissj\User\UserStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\AppTestCase;

class LandingLoopTest extends AppTestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function landingCases(): array
    {
        $cases = ['anonymous', 'withoutRole', 'otherEvent', 'participant'];
        foreach (UserRole::cases() as $role) {
            if ($role !== UserRole::Participant) {
                $cases[] = $role->value;
            }
        }

        return array_combine($cases, array_map(static fn (string $case): array => [$case], $cases));
    }

    #[DataProvider('landingCases')]
    public function testLandingEndsOnAPageWithinThreeRedirects(string $case): void
    {
        $app = $this->getTestApp();
        $event = $this->getService($app, EventRepository::class)->get(1);
        $this->logInAs($case, $event);
        $app = $this->getTestApp(false);

        $followed = $this->requestFollowingRedirects($this->createRequest($this->urlFor($app, 'landing', $event)));

        self::assertSame(200, $followed->response->getStatusCode(), implode(' -> ', $followed->paths));
        if ($case === 'otherEvent') {
            self::assertSame($this->urlFor($app, 'loginAskEmail', $event), $followed->finalPath());
            self::assertArrayNotHasKey('user', $_SESSION);
        }
    }

    public function testSessionOfOtherEventOnLoginPageShowsBothMessages(): void
    {
        $app = $this->getTestApp();
        $event = $this->getService($app, EventRepository::class)->get(1);
        $this->logInAs('otherEvent', $event);
        $app = $this->getTestApp(false);

        $followed = $this->requestFollowingRedirects(
            $this->createRequest($this->urlFor($app, 'loginAskEmail', $event)),
            5,
        );

        self::assertSame(200, $followed->response->getStatusCode(), implode(' -> ', $followed->paths));
        self::assertSame($this->urlFor($app, 'loginAskEmail', $event), $followed->finalPath());
        self::assertSame(
            [
                ['type' => 'warning', 'message' => $this->translate($app, 'flash.warning.loggedIn')],
                ['type' => 'warning', 'message' => $this->translate($app, 'flash.warning.wrongEvent')],
            ],
            $followed->shownMessages,
        );
    }

    private function logInAs(string $case, Event $event): void
    {
        $app = $this->getTestApp(false);

        switch ($case) {
            case 'anonymous':
                return;
            case 'withoutRole':
                $user = $this->createUser($app, $event, UserStatus::WithoutRole);
                $_SESSION['user'] = ['id' => $user->id];

                return;
            case 'participant':
                $participant = $this->createParticipantWithRole($app->getContainer(), 'ist', $event);
                $_SESSION['user'] = ['id' => $participant->getUserButNotNull()->id];

                return;
            case 'otherEvent':
                $otherEvent = $this->getTypedTestEvent($app, 'default', 'landing-loop-other-event');
                $participant = $this->createParticipantWithRole($app->getContainer(), 'ist', $otherEvent);
                $_SESSION['user'] = ['id' => $participant->getUserButNotNull()->id];

                return;
            default:
                $this->loginAdminForEvent($app, $event, UserRole::from($case));
        }
    }
}
