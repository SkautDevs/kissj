<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Application\DateTimeUtils;
use kissj\Device\DeviceLoginService;
use kissj\Device\DevicePairing;
use kissj\Device\DevicePairingPollStatus;
use kissj\Device\DevicePairingRepository;
use kissj\Device\DevicePairingService;
use kissj\Device\DevicePairingStatus;
use kissj\Device\DeviceSessionRepository;
use kissj\Event\Event;
use kissj\Participant\Participant;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class DeviceDisconnectTest extends AppTestCase
{
    private const string EVENT_SLUG = 'test-event-slug';
    private const string API_KEY = 'device-disconnect-test-key';

    public function testEverySessionOfTheParticipantIsDeleted(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Every session');
        $this->createDeviceSession($app, $participant);
        $this->createDeviceSession($app, $participant, expiresAt: DateTimeUtils::getDateTime('-1 day'));

        $this->service($app)->disconnectAllDevices($participant);

        self::assertSame(0, $this->countSessions($app, $participant));
        self::assertSame(0, $this->service($app)->countConnectedDevices($participant));
    }

    public function testADisconnectedSessionIsRefusedByTheApi(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Refused');
        $token = bin2hex(random_bytes(32));
        $this->createDeviceSession($app, $participant, $token);
        $request = $this->createApiRequest('/v3/programme/participant/session', self::API_KEY)
            ->withHeader('X-Kissj-Device-Session', $token);
        self::assertSame(200, $app->handle($request)->getStatusCode());

        $this->service($app)->disconnectAllDevices($participant);

        self::assertSame(401, $app->handle($request)->getStatusCode());
    }

    public function testAnApprovedCodeCannotBeCollected(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Uncollected');
        $pairing = $this->createApprovedPairing($app, $event, $participant);
        self::assertSame(1, $this->service($app)->countConnectedDevices($participant));

        $this->service($app)->disconnectAllDevices($participant);
        self::assertSame(0, $this->service($app)->countConnectedDevices($participant));
        $result = $this->service($app)->poll($pairing->deviceCode, $event);

        self::assertSame(DevicePairingPollStatus::Expired, $result->status);
        self::assertSame(0, $this->countSessions($app, $participant));
    }

    public function testACollectedPairingReissuesNoSession(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Collected');
        $pairing = $this->createApprovedPairing($app, $event, $participant);
        $collected = $this->service($app)->poll($pairing->deviceCode, $event);
        self::assertSame(DevicePairingPollStatus::Approved, $collected->status);
        self::assertSame(1, $this->countSessions($app, $participant));

        $this->service($app)->disconnectAllDevices($participant);
        $pairingRepository = $this->getService($app, DevicePairingRepository::class);
        $stored = $pairingRepository->get($pairing->id);
        $stored->lastPolledAt = null;
        $pairingRepository->persist($stored);
        $result = $this->service($app)->poll($pairing->deviceCode, $event);

        self::assertSame(DevicePairingPollStatus::Expired, $result->status);
        self::assertSame(0, $this->countSessions($app, $participant));
    }

    public function testAnUnusedLoginTokenStopsWorking(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Token');
        $loginService = $this->getService($app, DeviceLoginService::class);
        $loginToken = $loginService->create($participant);

        $this->service($app)->disconnectAllDevices($participant);
        $result = $loginService->exchange($loginToken, $event);

        self::assertSame(DevicePairingPollStatus::Expired, $result->status);
        self::assertSame(0, $this->countSessions($app, $participant));
    }

    public function testAnotherParticipantStaysConnected(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Leaving');
        $other = $this->createPaidIstOnEvent($app, $event, 'Staying');
        $this->createDeviceSession($app, $other);
        $othersPairing = $this->createApprovedPairing($app, $event, $other);
        $loginService = $this->getService($app, DeviceLoginService::class);
        $othersToken = $loginService->create($other);

        $this->service($app)->disconnectAllDevices($participant);

        self::assertSame(1, $this->countSessions($app, $other));
        self::assertSame(
            DevicePairingPollStatus::Approved,
            $this->service($app)->poll($othersPairing->deviceCode, $event)->status,
        );
        self::assertSame(
            DevicePairingPollStatus::Approved,
            $loginService->exchange($othersToken, $event)->status,
        );
    }

    public function testAPendingPairingOfTheEventStays(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Pending');
        $pairing = $this->createDevicePairing($app, $event);
        $pairingRepository = $this->getService($app, DevicePairingRepository::class);
        $expiresAt = DateTimeUtils::formatAtom($pairingRepository->get($pairing->id)->expiresAt);

        $this->service($app)->disconnectAllDevices($participant);

        $stored = $pairingRepository->get($pairing->id);
        self::assertSame(DevicePairingStatus::Pending, $stored->status);
        self::assertSame($expiresAt, DateTimeUtils::formatAtom($stored->expiresAt));
        $this->service($app)->approveEnteredCode($pairing->userCode, $event, $participant);
        self::assertSame(DevicePairingStatus::Approved, $pairingRepository->get($pairing->id)->status);
    }

    public function testNothingConnectedIsNotAnError(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Nothing');

        $this->service($app)->disconnectAllDevices($participant);

        self::assertSame(0, $this->service($app)->countConnectedDevices($participant));
    }

    public function testALongExpiredPairingKeepsItsExpiry(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeEventForApi($app, self::EVENT_SLUG, self::API_KEY);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Long expired');
        $pairing = $this->createDevicePairing(
            $app,
            $event,
            status: DevicePairingStatus::Consumed,
            expiresAt: DateTimeUtils::getDateTime('-3 days'),
        );
        $pairing->participant = $participant;
        $pairingRepository = $this->getService($app, DevicePairingRepository::class);
        $pairingRepository->persist($pairing);
        $expiresAt = DateTimeUtils::formatAtom($pairingRepository->get($pairing->id)->expiresAt);

        $this->service($app)->disconnectAllDevices($participant);

        self::assertSame($expiresAt, DateTimeUtils::formatAtom($pairingRepository->get($pairing->id)->expiresAt));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function service(App $app): DevicePairingService
    {
        return $this->getService($app, DevicePairingService::class);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function countSessions(App $app, Participant $participant): int
    {
        return $this->getService($app, DeviceSessionRepository::class)->countBy(['participant' => $participant]);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createApprovedPairing(App $app, Event $event, Participant $participant): DevicePairing
    {
        $pairing = $this->createDevicePairing($app, $event);
        $this->service($app)->approveEnteredCode($pairing->userCode, $event, $participant);

        return $pairing;
    }
}
