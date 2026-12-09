<?php

declare(strict_types=1);

namespace kissj\ApiClient;

use DateTimeInterface;
use kissj\Event\Event;
use kissj\Orm\Order;
use kissj\Orm\Repository;

/**
 * @table api_client
 *
 * @method ApiClient get(int $apiClientId)
 * @method ApiClient getOneBy(mixed[] $criteria)
 * @method list<ApiClient> findBy(mixed[] $criteria, Order[] $orders = [])
 * @method ApiClient|null findOneBy(mixed[] $criteria, Order[] $orders = [])
 */
class ApiClientRepository extends Repository
{
    /**
     * @return list<ApiClient>
     */
    public function findCurrentByKey(string $key, DateTimeInterface $now): array
    {
        return array_values(array_filter(
            $this->findBy(['key' => $key]),
            static fn (ApiClient $apiClient): bool => $apiClient->isCurrent($now),
        ));
    }

    public function findByEventAndType(Event $event, ApiClientType $type): ?ApiClient
    {
        return $this->findOneBy(['event' => $event, 'client_type' => $type->value]);
    }

    public function findCurrentClient(Event $event, ApiClientType $type, DateTimeInterface $now): ?ApiClient
    {
        $apiClient = $this->findByEventAndType($event, $type);
        if ($apiClient === null || $apiClient->isCurrent($now) === false) {
            return null;
        }

        return $apiClient;
    }

    public function hasCurrentClient(Event $event, ApiClientType $type, DateTimeInterface $now): bool
    {
        return $this->findCurrentClient($event, $type, $now) !== null;
    }
}
