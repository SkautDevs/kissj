<?php

declare(strict_types=1);

namespace kissj\ApiClient;

use DateTimeInterface;
use kissj\Event\Event;
use kissj\Orm\EntityDatetime;

/**
 * @property int                    $id
 * @property Event                  $event m:hasOne
 * @property ApiClientType          $clientType m:passThru(clientTypeFromString|clientTypeToString)
 * @property string                 $key
 * @property DateTimeInterface|null $validUntil m:passThru(dateFromString|dateToString)
 */
class ApiClient extends EntityDatetime
{
    public function clientTypeFromString(string $clientType): ApiClientType
    {
        return ApiClientType::from($clientType);
    }

    public function clientTypeToString(ApiClientType $clientType): string
    {
        return $clientType->value;
    }

    public function isCurrent(DateTimeInterface $now): bool
    {
        return $this->validUntil === null || $this->validUntil > $now;
    }
}
