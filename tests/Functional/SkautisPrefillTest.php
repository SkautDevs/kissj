<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Event\EventRepository;
use kissj\Participant\ParticipantRepository;
use kissj\User\UserLoginType;
use kissj\User\UserRepository;
use kissj\User\UserStatus;
use Tests\AppTestCase;

class SkautisPrefillTest extends AppTestCase
{
    public function testChoosingRoleWithoutSkautisSessionKeepsParticipantAndShowsErrorOnce(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $this->mutateEventForTest($app->getContainer(), $event, ['allowIsts' => true]);
        $user = $this->createUser($app, $event, UserStatus::WithoutRole);
        $user->loginType = UserLoginType::Skautis;
        $user->skautisHasMembership = true;
        $this->getService($app, UserRepository::class)->persist($user);
        $_SESSION['user'] = ['id' => $user->id];

        $followed = $this->requestFollowingRedirects(
            $this->createRequest($this->urlFor($app, 'setRole', $event), 'POST', ['role' => 'ist']),
        );

        self::assertSame(200, $followed->response->getStatusCode(), implode(' -> ', $followed->paths));
        $participant = $this->getService($this->getTestApp(false), ParticipantRepository::class)
            ->findParticipantFromUser($user);
        self::assertNotNull($participant);
        self::assertSame('ist', $participant->role?->value);
        self::assertSame(
            [
                [
                    'type' => 'error',
                    'message' => $this->translate($app, 'flash.error.skautisUserNotLoggedIn'),
                ],
            ],
            $followed->shownMessages,
        );
    }
}
