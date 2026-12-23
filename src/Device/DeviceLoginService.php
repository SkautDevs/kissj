<?php

declare(strict_types=1);

namespace kissj\Device;

use DateInterval;
use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use kissj\Telemetry\MetricName;
use kissj\Telemetry\Metrics;
use LogicException;
use Psr\Log\LoggerInterface;
use SensitiveParameter;

readonly class DeviceLoginService
{
    public function __construct(
        private DeviceLoginTokenRepository $deviceLoginTokenRepository,
        private ParticipantRepository $participantRepository,
        private DevicePairingService $devicePairingService,
        private LoggerInterface $logger,
        private Metrics $metrics,
    ) {
    }

    /** The returned token is the only copy, the database keeps its hash */
    public function create(Participant $participant): string
    {
        $user = $participant->getUserButNotNull();
        if ($this->devicePairingService->isDeviceAccessAllowed($user) === false) {
            throw new LogicException('Login token requested without device access');
        }

        $loginToken = DevicePairingCodes::generateSessionToken();
        $this->deviceLoginTokenRepository->transactional(
            function () use ($participant, $loginToken): void {
                // two creations at once would each leave a working token
                $this->participantRepository->lock($participant);

                // purge everyone's tokens before our own: two creations that each hold their own old token
                // would wait for the other's in the purge, a deadlock
                $now = DateTimeUtils::getDateTime();
                $this->deviceLoginTokenRepository->deleteExpiredBefore(
                    $now->sub(new DateInterval(DeviceLoginToken::RETENTION_AFTER_EXPIRY)),
                );
                $this->deviceLoginTokenRepository->deleteUnusedOfParticipant($participant);

                $token = new DeviceLoginToken();
                $token->participant = $participant;
                $token->tokenHash = DeviceLoginToken::hashToken($loginToken);
                $token->expiresAt = $now->add(new DateInterval(DeviceLoginToken::LIFETIME));
                $token->usedAt = null;
                $this->deviceLoginTokenRepository->persist($token);
            },
        );

        $this->logger->info('Device login token created', ['participantId' => $participant->id]);
        $this->metrics->count(MetricName::LoginTokensCreated, 1, ['event' => $user->event->slug]);

        return $loginToken;
    }

    public function exchange(#[SensitiveParameter] string $loginToken, Event $event): DevicePairingPollResult
    {
        $result = $this->deviceLoginTokenRepository->transactional(
            fn (): DevicePairingPollResult => $this->exchangeUnderLock(
                DeviceLoginToken::hashToken($loginToken),
                $event,
            ),
        );
        if ($result->status === DevicePairingPollStatus::Approved) {
            $this->logger->info('Device login token exchanged', ['eventId' => $event->id]);
            $this->metrics->count(MetricName::LoginTokensExchanged, 1, ['event' => $event->slug]);
        }

        return $result;
    }

    public function loginUrl(
        Event $event,
        Participant $participant,
        #[SensitiveParameter] string $loginToken,
    ): ?string {
        $eventAppUrl = $this->devicePairingService->eventAppUrl($event);

        return $eventAppUrl === null
            ? null
            : $eventAppUrl . 'prihlaseni?kod=' . $loginToken . '&ucastnik=' . $participant->id;
    }

    private function exchangeUnderLock(string $tokenHash, Event $event): DevicePairingPollResult
    {
        $tokenId = $this->deviceLoginTokenRepository->findByTokenHash($tokenHash)?->id;
        $token = $tokenId === null ? null : $this->deviceLoginTokenRepository->findWithLock($tokenId);
        $now = DateTimeUtils::getDateTime();
        if ($token === null || $token->isUsable($now) === false) {
            return DevicePairingPollResult::withoutSession(DevicePairingPollStatus::Expired);
        }

        $user = $token->participant->getUserButNotNull();
        if ($user->event->id !== $event->id || $this->devicePairingService->isDeviceAccessAllowed($user) === false) {
            return DevicePairingPollResult::withoutSession(DevicePairingPollStatus::Expired);
        }

        $token->usedAt = $now;
        $this->deviceLoginTokenRepository->persist($token);

        return $this->devicePairingService->issueSession(new DeviceSession(), $token->participant, $now);
    }
}
