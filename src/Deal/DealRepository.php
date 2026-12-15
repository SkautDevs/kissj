<?php

declare(strict_types=1);

namespace kissj\Deal;

use kissj\Orm\Order;
use kissj\Orm\Repository;
use kissj\Participant\Participant;

/**
 * @method Deal get(int $dealId)
 * @method Deal getOneBy(mixed[] $criteria)
 * @method list<Deal> findBy(mixed[] $criteria, Order[] $orders = [])
 * @method Deal|null findOneBy(mixed[] $criteria, Order[] $orders = [])
 */
class DealRepository extends Repository
{
    public function findOneForParticipant(Participant $participant, string $slug): ?Deal
    {
        return $this->findOneBy(['participant' => $participant, 'slug' => $slug]);
    }

    public function findByToken(string $token): ?Deal
    {
        return $this->findOneBy(['token' => $token]);
    }

    public function create(Participant $participant, string $slug, string $token): Deal
    {
        $deal = new Deal();
        $deal->slug = $slug;
        $deal->isDone = false;
        $deal->doneAt = null;
        $deal->urlAddress = '';
        $deal->data = '';
        $deal->token = $token;
        $deal->participant = $participant;

        $this->persist($deal);

        return $deal;
    }
}
