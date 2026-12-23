<?php

declare(strict_types=1);

namespace kissj\Deal;

use Dibi\UniqueConstraintViolationException;
use kissj\Application\DateTimeUtils;
use kissj\Authorization\RefusalException;
use kissj\Event\Event;
use kissj\Event\EventType\EventType;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRole;
use kissj\User\UserStatus;
use LogicException;

readonly class DealService
{
    public function __construct(
        private DealRepository $dealRepository,
    ) {
    }

    public function obtainDeal(Participant $participant, string $slug): Deal
    {
        $deal = $this->dealRepository->findOneForParticipant($participant, $slug);
        if ($deal === null) {
            return $this->createDeal($participant, $slug);
        }

        if ($deal->token === null) {
            $deal->token = $this->generateToken();
            $this->dealRepository->persist($deal);
        }

        return $deal;
    }

    /**
     * @return list<ParticipantDeal>
     */
    public function getOfferedDeals(Participant $participant, string $apiBaseUrl): array
    {
        if ($this->isOfferOpen($participant) === false) {
            return [];
        }

        return $this->buildDealsWithLinks($participant, $apiBaseUrl);
    }

    /**
     * @return array<string, non-empty-list<ParticipantRole>> slug of an offered deal => roles it is offered to
     */
    public function getRolesByOfferedDeal(Event $event): array
    {
        if ($this->isBeforeEndOf($event) === false) {
            return [];
        }

        $rolesBySlug = [];
        foreach (ParticipantRole::all() as $role) {
            foreach ($event->getEventType()->getEventDeals($role) as $eventDeal) {
                $rolesBySlug[$eventDeal->slug][] = $role;
            }
        }

        return $rolesBySlug;
    }

    /**
     * @param list<ParticipantDeal> $deals
     */
    public function isDealMissing(array $deals, string $slug): bool
    {
        return array_any(
            $deals,
            static fn (ParticipantDeal $deal): bool => $deal->slug === $slug && $deal->isDone === false,
        );
    }

    /**
     * @return list<ParticipantDeal>
     */
    private function buildDealsWithLinks(Participant $participant, string $apiBaseUrl): array
    {
        return array_map(
            function (EventDeal $eventDeal) use ($participant, $apiBaseUrl): ParticipantDeal {
                $deal = $this->obtainDeal($participant, $eventDeal->slug);

                return new ParticipantDeal(
                    $deal->slug,
                    $deal->isDone,
                    $deal->doneAt,
                    $this->buildLink($eventDeal, $deal, $apiBaseUrl),
                );
            },
            $this->getEventDeals($participant),
        );
    }

    /**
     * @return list<ParticipantDeal>
     */
    public function getOfferedDealMarks(Participant $participant): array
    {
        if ($this->isOfferOpen($participant) === false) {
            return [];
        }

        return $this->getDealMarks($participant);
    }

    /**
     * @return list<ParticipantDeal>
     */
    private function getDealMarks(Participant $participant): array
    {
        return array_map(
            function (EventDeal $eventDeal) use ($participant): ParticipantDeal {
                $deal = $this->dealRepository->findOneForParticipant($participant, $eventDeal->slug);

                if ($deal === null) {
                    return new ParticipantDeal($eventDeal->slug, false, null, null);
                }

                return new ParticipantDeal($eventDeal->slug, $deal->isDone, $deal->doneAt, null);
            },
            $this->getEventDeals($participant),
        );
    }

    public function markAsDoneByAdmin(Participant $participant, string $slug): Deal
    {
        if ($this->getEventType($participant)->isDealRequired($participant->getRoleOrFail(), $slug) === false) {
            throw new RefusalException(DealRefusal::UnknownDeal);
        }

        $deal = $this->obtainDeal($participant, $slug);
        if ($deal->isDone) {
            return $deal;
        }

        $deal->isDone = true;
        $deal->doneAt = DateTimeUtils::getDateTime();
        $deal->data = 'by admin';
        $this->dealRepository->persist($deal);

        return $deal;
    }

    public function getByToken(string $token): Deal
    {
        return $this->dealRepository->findByToken($token) ?? throw new RefusalException(DealRefusal::UnknownToken);
    }

    public function complete(string $token): Deal
    {
        $deal = $this->getByToken($token);
        if ($deal->isDone) {
            return $deal;
        }

        $deal->isDone = true;
        $deal->doneAt = DateTimeUtils::getDateTime();
        $this->dealRepository->persist($deal);

        return $deal;
    }

    /**
     * @return list<ParticipantDeal>
     */
    public function getDealsForAdmin(Participant $participant, string $apiBaseUrl): array
    {
        if ($this->isOfferOpen($participant)) {
            return $this->buildDealsWithLinks($participant, $apiBaseUrl);
        }

        return $this->getDealMarks($participant);
    }

    /**
     * @return list<EventDeal>
     */
    private function getEventDeals(Participant $participant): array
    {
        return $this->getEventType($participant)->getEventDeals($participant->getRoleOrFail());
    }

    private function getEventType(Participant $participant): EventType
    {
        return $participant->getUserButNotNull()->event->eventType;
    }

    private function buildLink(EventDeal $eventDeal, Deal $deal, string $apiBaseUrl): string
    {
        $token = $deal->token ?? throw new LogicException('Deal has no token');

        return $eventDeal->address . '#token=' . $token . '&api=' . rawurlencode($apiBaseUrl);
    }

    private function createDeal(Participant $participant, string $slug): Deal
    {
        try {
            return $this->dealRepository->create($participant, $slug, $this->generateToken());
        } catch (UniqueConstraintViolationException) {
            return $this->dealRepository->findOneForParticipant($participant, $slug)
                ?? throw new LogicException('Deal of a participant vanished after a unique constraint violation');
        }
    }

    private function generateToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    private function isOfferOpen(Participant $participant): bool
    {
        $user = $participant->getUserButNotNull();

        return $user->status !== UserStatus::Cancelled && $this->isBeforeEndOf($user->event);
    }

    private function isBeforeEndOf(Event $event): bool
    {
        return DateTimeUtils::getDay(DateTimeUtils::getDateTime()) <= $event->endDay;
    }
}
