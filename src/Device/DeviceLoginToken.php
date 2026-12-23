<?php

declare(strict_types=1);

namespace kissj\Device;

use DateInterval;
use DateTimeInterface;
use kissj\Application\DateTimeUtils;
use kissj\Orm\EntityDatetime;
use kissj\Participant\Participant;
use SensitiveParameter;

/**
 * @property int                    $id
 * @property Participant            $participant m:hasOne
 * @property string                 $tokenHash
 * @property DateTimeInterface      $expiresAt m:passThru(dateFromString|dateToString)
 * @property DateTimeInterface|null $usedAt m:passThru(dateFromString|dateToString)
 */
class DeviceLoginToken extends EntityDatetime
{
    public const string LIFETIME = 'PT5M'; // 5 minutes
    public const string RETENTION_AFTER_EXPIRY = 'P1D'; // 1 day

    public function isUsable(DateTimeInterface $now): bool
    {
        return $this->usedAt === null && $this->expiresAt > $now;
    }

    public static function lifetimeInSeconds(): int
    {
        return DateTimeUtils::getDateTime('@0')->add(new DateInterval(self::LIFETIME))->getTimestamp();
    }

    public static function hashToken(#[SensitiveParameter] string $loginToken): string
    {
        return hash('sha256', $loginToken);
    }
}
