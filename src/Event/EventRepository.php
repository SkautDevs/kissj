<?php

declare(strict_types=1);

namespace kissj\Event;

use kissj\Application\DateTimeUtils;
use kissj\Orm\Order;
use kissj\Orm\Relation;
use kissj\Orm\Repository;

/**
 * @method Event get(int $id)
 * @method Event getOneBy(mixed[] $criteria)
 * @method list<Event> findBy(mixed[] $criteria, Order[] $orders = [])
 * @method Event|null findOneBy(mixed[] $criteria, Order[] $orders = [])
 */
class EventRepository extends Repository
{
    /**
     * @return list<Event>
     */
    public function findActiveEvents(): array
    {
        return $this->findBy([
            'end_day' => new Relation(DateTimeUtils::formatAtom(DateTimeUtils::getDateTime('-1 month')), '>'),
        ]);
    }

    /**
     * @return list<Event>
     */
    public function findActiveAutopaymentsOnEvents(): array
    {
        return $this->findBy([
            'automatic_payment_pairing' => true,
            'start_registration' => new Relation(DateTimeUtils::formatAtom(DateTimeUtils::getDateTime()), '<'),
            'end_day' => new Relation(DateTimeUtils::formatAtom(DateTimeUtils::getDateTime('-3 month')), '>'),
        ]);
    }

    /**
     * @return list<Event>
     */
    public function findAll(): array
    {
        return $this->findBy([], [new Order('start_day')]);
    }

    public function findBySlug(string $eventSlug): ?Event
    {
        return $this->findOneBy(['slug' => $eventSlug]);
    }

    public function lockForCapacity(Event $event): void
    {
        $this->lockRow($event->id);
    }

    public function generateNewOrganizingTeamRegistrationToken(Event $event): string
    {
        $event->organizingTeamRegistrationToken = bin2hex(random_bytes(16));
        $this->persist($event);

        return $event->organizingTeamRegistrationToken;
    }

    public function generateNewTechnicalTeamRegistrationToken(Event $event): string
    {
        $event->technicalTeamRegistrationToken = bin2hex(random_bytes(16));
        $this->persist($event);

        return $event->technicalTeamRegistrationToken;
    }
}
