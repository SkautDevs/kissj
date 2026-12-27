<?php

declare(strict_types=1);

namespace kissj\BankPayment;

use kissj\Event\Event;
use kissj\Orm\EntityNotFoundException;
use kissj\Orm\Order;
use kissj\Orm\Repository;

/**
 * @method BankPayment get(int $bankPaymentId)
 * @method BankPayment getOneBy(mixed[] $criteria)
 * @method BankPayment[] findBy(mixed[] $criteria, Order[] $orders = [])
 * @method BankPayment|null findOneBy(mixed[] $criteria, Order[] $orders = [])
 */
class BankPaymentRepository extends Repository
{
    public function getById(int $bankPaymentId, Event $event): BankPayment
    {
        $bankPayment = $this->findOneBy(['id' => $bankPaymentId, 'event' => $event]);
        if ($bankPayment === null) {
            throw new EntityNotFoundException(sprintf('Bank payment with ID %s not found', $bankPaymentId));
        }

        return $bankPayment;
    }

    /**
     * @return BankPayment[]
     */
    public function getAllBankPaymentsOrdered(Event $event): array
    {
        return $this->findBy(
            ['event' => $event],
            [new Order('id', Order::DIRECTION_DESC)],
        );
    }

    /**
     * @return BankPayment[]
     */
    public function getBankPaymentsOrderedWithStatus(Event $event, string $status): array
    {
        return $this->findBy(
            [
                'event' => $event,
                'status' => $status,
            ],
            [new Order('id', Order::DIRECTION_DESC)],
        );
    }

    public function hasUnresolvedWithVariableSymbol(Event $event, string $variableSymbol): bool
    {
        $qb = $this->createFluent();
        $qb->where('event_id = %i', $event->id);
        $qb->where('variable_symbol = %s', $variableSymbol);
        $qb->where('status IN %in', [BankPayment::STATUS_FRESH, BankPayment::STATUS_UNKNOWN]);

        return $qb->fetch() !== null;
    }

    public function getLastBankPaymentId(Event $event): ?string
    {
        $bankPayment = $this->findOneBy(
            ['event' => $event],
            [new Order('bank_id', Order::DIRECTION_DESC)],
        );

        return $bankPayment?->bankId;
    }

    /**
     * @param list<string> $bankIds
     * @return list<string>
     */
    public function findExistingBankIds(Event $event, array $bankIds): array
    {
        if ($bankIds === []) {
            return [];
        }

        $qb = $this->connection->select('bank_id')->from($this->getTable());
        $qb->where('event_id = %i AND bank_id IN %in', $event->id, $bankIds);

        $existingBankIds = [];
        foreach ($qb->fetchPairs(null, 'bank_id') as $bankId) {
            if (is_string($bankId)) {
                $existingBankIds[] = $bankId;
            }
        }

        return $existingBankIds;
    }
}
