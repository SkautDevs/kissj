<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Event\Event;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class RequestTooLargeTest extends AppTestCase
{
    public function testDroppedBodyChangesNothingAndIsRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $participant = $this->logInOpenIstWithFirstName($app, $event);

        $followed = $this->requestFollowingRedirects(
            $this->createOversizedRequest($this->urlFor($app, 'changeDetails', $event)),
        );

        $this->assertRefusedTo(
            $app,
            $followed,
            $event,
            'dashboard',
            'error',
            'flash.error.requestTooLarge',
            ['%max%' => $this->postMaxSizeInMegabytes()],
        );
        self::assertSame('Kept', $this->getFreshParticipant($app, $participant)->firstName);
        self::assertCount(1, $followed->shownMessages);
    }

    public function testEmptyPostWithoutOversizedLengthIsNotRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $this->logInOpenIstWithFirstName($app, $event);

        $followed = $this->requestFollowingRedirects(
            $this->createRequest($this->urlFor($app, 'confirmCloseRegistration', $event), 'POST'),
        );

        self::assertNotContains(
            [
                'type' => 'error',
                'message' => $this->translate(
                    $app,
                    'flash.error.requestTooLarge',
                    ['%max%' => $this->postMaxSizeInMegabytes()],
                ),
            ],
            $followed->shownMessages,
        );
        self::assertSame(200, $followed->response->getStatusCode());
    }

    public function testGetIsNotRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $this->logInOpenIstWithFirstName($app, $event);
        $postMaxSize = ini_parse_quantity((string)ini_get('post_max_size'));
        self::assertGreaterThan(0, $postMaxSize);

        $followed = $this->requestFollowingRedirects(
            $this->createRequest($this->urlFor($app, 'showDetailsChangeable', $event))
                ->withHeader('Content-Length', (string)($postMaxSize + 1)),
        );

        self::assertSame(200, $followed->response->getStatusCode());
        self::assertSame($this->urlFor($app, 'showDetailsChangeable', $event), $followed->finalPath());
        self::assertSame([], $followed->shownMessages);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function logInOpenIstWithFirstName(App $app, Event $event): Participant
    {
        $participant = $this->createParticipantWithRole($app->getContainer(), 'ist', $event);
        $participant->firstName = 'Kept';
        $this->getService($app, ParticipantRepository::class)->persist($participant);
        $_SESSION['user'] = ['id' => $participant->getUserButNotNull()->id];

        return $participant;
    }
}
