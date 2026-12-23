<?php

declare(strict_types=1);

namespace kissj\Device;

use DateTimeInterface;
use kissj\Application\DateTimeUtils;
use kissj\Orm\Order;
use kissj\Orm\Repository;
use kissj\Participant\Participant;

/**
 * @table device_login_token
 *
 * @method DeviceLoginToken get(int $loginTokenId)
 * @method DeviceLoginToken getOneBy(mixed[] $criteria)
 * @method DeviceLoginToken[] findBy(mixed[] $criteria, Order[] $orders = [])
 * @method DeviceLoginToken|null findOneBy(mixed[] $criteria, Order[] $orders = [])
 * @method DeviceLoginToken|null findWithLock(int $loginTokenId)
 */
class DeviceLoginTokenRepository extends Repository
{
    public function findByTokenHash(string $tokenHash): ?DeviceLoginToken
    {
        return $this->findOneBy(['token_hash' => $tokenHash]);
    }

    public function deleteUnusedOfParticipant(Participant $participant): void
    {
        $this->connection->delete($this->getTable())
            ->where('participant_id = %i', $participant->id)
            ->where('used_at IS NULL')
            ->execute();
    }

    public function deleteExpiredBefore(DateTimeInterface $before): void
    {
        $this->connection->delete($this->getTable())
            ->where('expires_at < %s', DateTimeUtils::formatAtom($before))
            ->execute();
    }
}
