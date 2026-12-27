<?php

declare(strict_types=1);

namespace kissj\Programme;

use kissj\Application\DateTimeUtils;
use kissj\Order\ParticipantOrderRepository;
use kissj\Participant\Participant;

readonly class ProgrammeOrderService
{
    public function __construct(
        private ProgrammeRepository $programmeRepository,
        private ProgrammeEnrolmentRepository $programmeEnrolmentRepository,
        private ParticipantOrderRepository $participantOrderRepository,
        private ProgrammePricing $programmePricing,
    ) {
    }

    /**
     * @return list<ProgrammeOffer>
     */
    public function findOffers(Participant $participant): array
    {
        $event = $participant->getUserButNotNull()->event;
        if ($participant->role === null || $event->eventType->isPaidProgrammesAllowed() === false) {
            return [];
        }

        $programmes = $this->programmeRepository->findActiveForEvent($event);
        $prices = $this->programmePricing->getPrices($programmes, $participant);
        $now = DateTimeUtils::getDateTime();

        $offers = [];
        foreach ($programmes as $programme) {
            $price = $prices[$programme->id];
            if (
                $price->isFree()
                || $programme->hasStarted($now)
                || $programme->isForRole($participant->role) === false
                || $programme->isForSubcamp($participant->getGroupSubcamp()) === false
            ) {
                continue;
            }

            $offers[] = new ProgrammeOffer(
                $programme->id,
                $price,
                $event->currency,
                $event->eventType->calculateOrderDueDate($now, $programme->start, $event->endDay),
            );
        }

        return $offers;
    }

    /**
     * @return list<ProgrammeOrder>
     */
    public function findOrders(Participant $participant): array
    {
        if ($participant->getUserButNotNull()->event->eventType->isPaidProgrammesAllowed() === false) {
            return [];
        }

        $programmeIds = [];
        foreach ($this->programmeEnrolmentRepository->findActiveForParticipant($participant) as $enrolment) {
            $programmeIds[$enrolment->id] = $enrolment->programme->id;
        }

        $orders = [];
        $liveOrders = $this->participantOrderRepository->findLiveByEnrolmentIds(array_keys($programmeIds));
        foreach ($liveOrders as $enrolmentId => $order) {
            $orders[] = new ProgrammeOrder($programmeIds[$enrolmentId], $order);
        }

        return [...$orders, ...$this->findExpiredOrders($participant)];
    }

    /**
     * @return list<ProgrammeOrder>
     */
    private function findExpiredOrders(Participant $participant): array
    {
        $now = DateTimeUtils::getDateTime();

        $orders = [];
        foreach ($this->participantOrderRepository->findExpiredForParticipant($participant) as $order) {
            foreach ($order->lines as $line) {
                $programme = $line->programmeEnrolment?->programme;
                if ($programme === null || $programme->deletedAt !== null || $programme->hasStarted($now)) {
                    continue;
                }

                $orders[] = new ProgrammeOrder($programme->id, $order);
            }
        }

        return $orders;
    }
}
