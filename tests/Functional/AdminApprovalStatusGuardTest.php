<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Authorization\RefusalException;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Participant\Ist\IstRepository;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantService;
use kissj\Payment\PaymentRepository;
use kissj\User\User;
use kissj\User\UserRepository;
use kissj\User\UserStatus;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class AdminApprovalStatusGuardTest extends AppTestCase
{
    public function testJsonApproveRefusesOpenParticipant(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Open);

        $app = $this->loginAdminForEvent($app, $event);
        $sentTo = $this->captureSentMessageRecipients($app);
        $response = $app->handle($this->createRequest($this->approvePath('/v3', $event, $ist), 'POST'));

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(
            [
                'error' => 'notWaitingForApproval',
                'message' => $this->translate($app, 'flash.warning.notWaitingForApproval'),
            ],
            json_decode((string)$response->getBody(), true, 512, JSON_THROW_ON_ERROR),
        );
        self::assertSame('open', $this->freshUser($app, $ist)->status->value);
        self::assertNull($this->getService($app, IstRepository::class)->get($ist->id)->registrationApproveDate);
        self::assertSame(0, $this->countRecipient($sentTo, $ist));
    }

    public function testApproveRefusesPaidParticipant(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);

        try {
            $this->getService($app, ParticipantService::class)->approveRegistration($ist);
            self::fail('Paid participant was approved');
        } catch (RefusalException $e) {
            self::assertSame('notWaitingForApproval', $e->refusal->reason->code());
        }

        self::assertSame('paid', $this->freshUser($app, $ist)->status->value);
        self::assertSame([], $this->getService($app, PaymentRepository::class)->findRegistrationPayments($ist));
    }

    public function testApproveOfApprovedParticipantStillSaysAlreadyApproved(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);

        try {
            $this->getService($app, ParticipantService::class)->approveRegistration($ist);
            self::fail('Approved participant was approved again');
        } catch (RefusalException $e) {
            self::assertSame('alreadyApproved', $e->refusal->reason->code());
        }
    }

    public function testApproveAcceptsClosedParticipant(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Closed);

        $app = $this->loginAdminForEvent($app, $event);
        $response = $app->handle($this->createRequest($this->approvePath('/v3', $event, $ist), 'POST'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('paid', $this->freshUser($app, $ist)->status->value);
    }

    public function testDenyRefusesOpenParticipant(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Open);

        $app = $this->loginAdminForEvent($app, $event);
        $sentTo = $this->captureSentMessageRecipients($app);
        $response = $app->handle($this->createRequest(
            $this->denyPath($event, $ist),
            'POST',
            ['reason' => 'stale tab'],
        ));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame($this->urlFor($app, 'landing', $event), $response->getHeaderLine('Location'));
        self::assertContains($this->translate($app, 'flash.warning.notWaitingForApproval'), $this->flashed($app));
        self::assertSame('open', $this->freshUser($app, $ist)->status->value);
        self::assertSame(0, $this->countRecipient($sentTo, $ist));
    }

    public function testDenyRefusesApprovedParticipant(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);

        $app = $this->loginAdminForEvent($app, $event);
        $sentTo = $this->captureSentMessageRecipients($app);
        $response = $app->handle($this->createRequest(
            $this->denyPath($event, $ist),
            'POST',
            ['reason' => 'stale tab'],
        ));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame($this->urlFor($app, 'landing', $event), $response->getHeaderLine('Location'));
        self::assertContains($this->translate($app, 'flash.warning.notWaitingForApproval'), $this->flashed($app));
        self::assertSame('approved', $this->freshUser($app, $ist)->status->value);
        self::assertSame(0, $this->countRecipient($sentTo, $ist));
    }

    public function testDenyUnlocksClosedParticipant(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Closed);

        $app = $this->loginAdminForEvent($app, $event);
        $sentTo = $this->captureSentMessageRecipients($app);
        $response = $app->handle($this->createRequest(
            $this->denyPath($event, $ist),
            'POST',
            ['reason' => 'stale tab'],
        ));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame($this->urlFor($app, 'admin-show-approving', $event), $response->getHeaderLine('Location'));
        self::assertSame('open', $this->freshUser($app, $ist)->status->value);
        self::assertSame(1, $this->countRecipient($sentTo, $ist));
    }

    private function approvePath(string $prefix, Event $event, Participant $participant): string
    {
        return $prefix . '/event/' . $event->slug . '/admin/approving/approveParticipant/' . $participant->id;
    }

    private function denyPath(Event $event, Participant $participant): string
    {
        return '/v2/event/' . $event->slug . '/admin/approving/denyParticipant/' . $participant->id;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function freshUser(App $app, Participant $participant): User
    {
        return $this->getService($app, UserRepository::class)->get($participant->getUserButNotNull()->id);
    }

    /**
     * @param iterable<string> $recipients
     */
    private function countRecipient(iterable $recipients, Participant $participant): int
    {
        return count(array_filter(
            [...$recipients],
            static fn (string $address): bool => $address === $participant->getUserButNotNull()->email,
        ));
    }
}
