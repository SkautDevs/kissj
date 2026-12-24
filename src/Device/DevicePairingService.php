<?php

declare(strict_types=1);

namespace kissj\Device;

use DateInterval;
use DateTimeInterface;
use kissj\ApiClient\ApiClientRepository;
use kissj\ApiClient\ApiClientType;
use kissj\Application\DateTimeUtils;
use kissj\Authorization\RefusalException;
use kissj\Event\Event;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use kissj\Settings\EnvSettings;
use kissj\Telemetry\MetricName;
use kissj\Telemetry\Metrics;
use kissj\User\User;
use kissj\User\UserStatus;
use LogicException;
use Psr\Log\LoggerInterface;

readonly class DevicePairingService
{
    public const int MAX_PENDING_PER_EVENT = 1000;
    private const int MAX_FAILED_ATTEMPTS_PER_HOUR = 10;
    private const int MAX_USER_CODE_DRAWS = 10;
    // ISO 8601 duration of 7 days: pairings and device sessions of the event stay in the database
    // for 7 days after they expire, then the next pairing start deletes them
    private const string RETENTION_AFTER_EXPIRY = 'P7D';

    public function __construct(
        private DevicePairingRepository $devicePairingRepository,
        private DevicePairingAttemptRepository $devicePairingAttemptRepository,
        private DeviceSessionRepository $deviceSessionRepository,
        private ParticipantRepository $participantRepository,
        private ApiClientRepository $apiClientRepository,
        private DeviceLoginTokenRepository $deviceLoginTokenRepository,
        private LoggerInterface $logger,
        private Metrics $metrics,
        private EnvSettings $envSettings,
    ) {
    }

    public function isDeviceAccessAllowed(User $user): bool
    {
        return $user->status !== UserStatus::Cancelled && $this->hasEventApp($user->event);
    }

    public function hasEventApp(Event $event): bool
    {
        return $this->apiClientRepository->hasCurrentClient($event, ApiClientType::Event, DateTimeUtils::getDateTime());
    }

    public function countConnectedDevices(Participant $participant): int
    {
        $now = DateTimeUtils::getDateTime();

        return $this->deviceSessionRepository->countActiveForParticipant($participant, $now)
            + $this->devicePairingRepository->countApprovedForParticipant($participant, $now);
    }

    public function eventAppUrl(Event $event): ?string
    {
        if ($this->envSettings->eventAppUrl === '') {
            return null;
        }

        return rtrim($this->envSettings->eventAppUrl, '/') . '/' . $event->slug . '/';
    }

    public function start(Event $event, string $deviceId): ?DevicePairing
    {
        $pairing = $this->devicePairingRepository->transactional(
            function () use ($event, $deviceId): ?DevicePairing {
                $this->devicePairingRepository->lockForEvent($event);
                $now = DateTimeUtils::getDateTime();
                $retentionBoundary = $now->sub(new DateInterval(self::RETENTION_AFTER_EXPIRY));
                $this->devicePairingRepository->deleteExpiredBefore($event, $retentionBoundary);
                $this->deviceSessionRepository->deleteExpiredBefore($event, $retentionBoundary);
                $this->devicePairingRepository->replacePendingOfDevice($event, $deviceId);
                $pendingCount = $this->devicePairingRepository->countPendingUnexpired($event, $now);
                if ($pendingCount >= self::MAX_PENDING_PER_EVENT) {
                    return null;
                }

                $pairing = new DevicePairing();
                $pairing->event = $event;
                $pairing->deviceId = $deviceId;
                $pairing->userCode = $this->drawFreeUserCode($event, $now);
                $pairing->deviceCode = DevicePairingCodes::generateDeviceCode();
                $pairing->status = DevicePairingStatus::Pending;
                $pairing->expiresAt = $now->add(new DateInterval(DevicePairing::LIFETIME));
                $this->devicePairingRepository->persist($pairing);

                return $pairing;
            },
        );
        if ($pairing === null) {
            $this->logger->warning('Device pairing refused, pending cap reached', ['eventId' => $event->id]);
            $this->metrics->count(MetricName::PairingsRefused, 1, ['event' => $event->slug, 'reason' => 'cap']);

            return null;
        }

        $this->metrics->count(MetricName::PairingsStarted, 1, ['event' => $event->slug]);

        return $pairing;
    }

    public function purgePending(Event $event): int
    {
        $count = $this->devicePairingRepository->deletePending($event);
        $this->logger->warning('Pending device pairings purged by admin', ['eventId' => $event->id, 'count' => $count]);
        $this->metrics->count(MetricName::PairingsPurged, $count, ['event' => $event->slug]);

        return $count;
    }

    public function poll(string $deviceCode, Event $event): DevicePairingPollResult
    {
        $pairingId = $this->devicePairingRepository->findByDeviceCode($deviceCode, $event)?->id;
        if ($pairingId === null) {
            return DevicePairingPollResult::withoutSession(DevicePairingPollStatus::Expired);
        }

        return $this->devicePairingRepository->transactional(
            fn (): DevicePairingPollResult => $this->pollUnderLock($pairingId),
        );
    }

    public function approveEnteredCode(
        string $enteredCode,
        Event $event,
        Participant $participant,
    ): void {
        $result = $this->devicePairingRepository->transactional(
            function () use ($enteredCode, $event, $participant): DevicePairing|DevicePairingRefusal {
                $this->participantRepository->lock($participant);

                if ($this->isLockedOut($participant)) {
                    return DevicePairingRefusal::TooManyAttempts;
                }

                $pairing = $this->findPendingByEnteredCode($enteredCode, $event, $participant);
                if ($pairing instanceof DevicePairingRefusal) {
                    return $pairing;
                }

                $lockedPairing = $this->lockUndecidedPairing($pairing);
                if ($lockedPairing === null) {
                    return DevicePairingRefusal::CodeAlreadyUsed;
                }

                $lockedPairing->status = DevicePairingStatus::Approved;
                $lockedPairing->participant = $participant;
                $this->devicePairingRepository->persist($lockedPairing);

                return $lockedPairing;
            },
        );
        if ($result instanceof DevicePairingRefusal) {
            throw new RefusalException($result);
        }

        $this->logger->info('Device pairing approved', [
            'pairingId' => $result->id,
            'participantId' => $participant->id,
        ]);
        $this->metrics->count(MetricName::PairingsApproved, 1, ['event' => $result->event->slug]);
    }

    public function revokeSession(DeviceSession $session): void
    {
        $participant = $session->participant;
        $this->devicePairingRepository->transactional(function () use ($session): void {
            $pairingId = $this->devicePairingRepository->findByDeviceSession($session)?->id;
            $pairing = $pairingId === null ? null : $this->devicePairingRepository->findWithLock($pairingId);
            if ($pairing !== null) {
                // within its grace minute the pairing would issue a new session to whoever polls its device code
                $pairing->expire(DateTimeUtils::getDateTime());
                $pairing->deviceSession = null;
                $this->devicePairingRepository->persist($pairing);
            }

            $this->deviceSessionRepository->delete($session);
        });

        $this->logger->info('Device session revoked', ['participantId' => $participant->id]);
        $this->metrics->count(
            MetricName::SessionsRevoked,
            1,
            ['event' => $participant->getUserButNotNull()->event->slug],
        );
    }

    public function disconnectAllDevices(Participant $participant): void
    {
        $sessionCount = $this->devicePairingRepository->transactional(function () use ($participant): int {
            $this->participantRepository->lock($participant);
            // sessions last: a login or a poll in flight holds its token or pairing row,
            // so its new session is seen here
            $this->deviceLoginTokenRepository->deleteUnusedOfParticipant($participant);
            $this->devicePairingRepository->expireOfParticipant($participant, DateTimeUtils::getDateTime());

            return $this->deviceSessionRepository->deleteOfParticipant($participant);
        });

        $this->logger->info('All devices disconnected by participant', [
            'participantId' => $participant->id,
            'sessions' => $sessionCount,
        ]);
        $this->metrics->count(
            MetricName::SessionsRevoked,
            $sessionCount,
            ['event' => $participant->getUserButNotNull()->event->slug],
        );
    }

    /** Gives the session a new token, a token it had before stops working */
    public function issueSession(
        DeviceSession $session,
        Participant $participant,
        DateTimeInterface $now,
    ): DevicePairingPollResult {
        $sessionToken = DevicePairingCodes::generateSessionToken();
        $session->participant = $participant;
        $session->tokenHash = DeviceSession::hashToken($sessionToken);
        $session->extend($now);
        $this->deviceSessionRepository->persist($session);

        return DevicePairingPollResult::approved($sessionToken, $session->expiresAt);
    }

    private function findPendingByEnteredCode(
        string $entered,
        Event $event,
        Participant $participant,
    ): DevicePairing|DevicePairingRefusal {
        $now = DateTimeUtils::getDateTime();
        $userCode = DevicePairingCodes::normaliseUserCode($entered);
        $pairing = $this->devicePairingRepository->findPendingByUserCode($userCode, $event, $now);
        if ($pairing !== null) {
            return $pairing;
        }

        $after = $now->sub(new DateInterval(DevicePairing::LIFETIME));
        if ($this->devicePairingRepository->existsCreatedAfter($userCode, $event, $after)) {
            $this->metrics->count(MetricName::PairingsRefused, 1, ['event' => $event->slug, 'reason' => 'used_code']);

            return DevicePairingRefusal::CodeAlreadyUsed;
        }

        $attempt = new DevicePairingAttempt();
        $attempt->participant = $participant;
        $this->devicePairingAttemptRepository->persist($attempt);
        $this->devicePairingAttemptRepository->deleteOlderThan($participant, $now->modify('-1 hour'));
        $this->metrics->count(MetricName::PairingsRefused, 1, ['event' => $event->slug, 'reason' => 'invalid_code']);

        return DevicePairingRefusal::InvalidCode;
    }

    private function isLockedOut(Participant $participant): bool
    {
        $since = DateTimeUtils::getDateTime('-1 hour');
        $failedAttempts = $this->devicePairingAttemptRepository->countSince($participant, $since);
        if ($failedAttempts < self::MAX_FAILED_ATTEMPTS_PER_HOUR) {
            return false;
        }

        $this->logger->warning('Device pairing refused, participant locked out', [
            'participantId' => $participant->id,
        ]);
        $this->metrics->count(MetricName::PairingsRefused, 1, [
            'event' => $participant->getUserButNotNull()->event->slug,
            'reason' => 'lockout',
        ]);

        return true;
    }

    private function lockUndecidedPairing(DevicePairing $pairing): ?DevicePairing
    {
        $lockedPairing = $this->devicePairingRepository->findWithLock($pairing->id);
        if (
            $lockedPairing === null
            || $lockedPairing->status !== DevicePairingStatus::Pending
            || $lockedPairing->isExpired(DateTimeUtils::getDateTime())
        ) {
            return null;
        }

        return $lockedPairing;
    }

    private function pollUnderLock(int $pairingId): DevicePairingPollResult
    {
        $pairing = $this->devicePairingRepository->findWithLock($pairingId);
        $now = DateTimeUtils::getDateTime();
        if ($pairing === null || $pairing->isExpired($now)) {
            return DevicePairingPollResult::withoutSession(DevicePairingPollStatus::Expired);
        }

        if ($pairing->isPolledTooSoon($now)) {
            return DevicePairingPollResult::withoutSession(DevicePairingPollStatus::SlowDown);
        }

        $pairing->lastPolledAt = $now;
        $this->devicePairingRepository->persist($pairing);

        return match ($pairing->status) {
            DevicePairingStatus::Pending => DevicePairingPollResult::withoutSession(DevicePairingPollStatus::Pending),
            DevicePairingStatus::Approved, DevicePairingStatus::Consumed => $this->consumePairing($pairing, $now),
            DevicePairingStatus::Replaced => DevicePairingPollResult::withoutSession(DevicePairingPollStatus::Expired),
        };
    }

    private function consumePairing(DevicePairing $pairing, DateTimeInterface $now): DevicePairingPollResult
    {
        $session = $pairing->deviceSession ?? new DeviceSession();
        $participant = $pairing->participant
            ?? throw new LogicException('Approved device pairing has no participant');
        $result = $this->issueSession($session, $participant, $now);

        if ($pairing->status === DevicePairingStatus::Approved) {
            $pairing->status = DevicePairingStatus::Consumed;
            $pairing->expiresAt = $now;
        }
        $pairing->deviceSession = $session;
        $this->devicePairingRepository->persist($pairing);

        return $result;
    }

    private function drawFreeUserCode(Event $event, DateTimeInterface $now): string
    {
        for ($draw = 0; $draw < self::MAX_USER_CODE_DRAWS; ++$draw) {
            $userCode = DevicePairingCodes::generateUserCode();
            if ($this->devicePairingRepository->findPendingByUserCode($userCode, $event, $now) === null) {
                return $userCode;
            }
        }

        throw new LogicException('Failed to draw a free device pairing user code');
    }
}
