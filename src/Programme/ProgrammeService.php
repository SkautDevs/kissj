<?php

declare(strict_types=1);

namespace kissj\Programme;

use DateTimeImmutable;
use Dibi\UniqueConstraintViolationException;
use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Order\OrderReleaseCause;
use kissj\Order\OrderService;
use kissj\Order\ReleasedOrder;
use LogicException;
use Psr\Log\LoggerInterface;

readonly class ProgrammeService
{
    public function __construct(
        private ProgrammeRepository $programmeRepository,
        private ProgrammeEnrolmentRepository $programmeEnrolmentRepository,
        private ProgrammeSectionRepository $programmeSectionRepository,
        private EventRepository $eventRepository,
        private ProgrammeEnrolmentService $programmeEnrolmentService,
        private OrderService $orderService,
        private LoggerInterface $logger,
    ) {
    }

    public function createProgramme(Event $event, ProgrammeData $data): Programme
    {
        $programme = new Programme();
        $programme->event = $event;
        $this->fillProgramme($programme, $data);
        $this->programmeRepository->persist($programme);

        return $programme;
    }

    public function updateProgramme(Programme $programme, ProgrammeData $data): void
    {
        $this->notifyAutoenrolled($this->updateWithoutEmails($programme, $data));
    }

    /**
     * @return list<ReleasedOrder>
     */
    public function updateWithoutEmails(Programme $programme, ProgrammeData $data): array
    {
        $this->fillProgramme($programme, $data);
        $freed = $this->programmeRepository->transactional(function () use ($programme): FreedEnrolments {
            $this->programmeRepository->persist($programme);

            return $programme->isAutoenrolled
                ? $this->freeAllEnrolments($programme, DateTimeUtils::getDateTime())
                : new FreedEnrolments(0, []);
        });

        if ($freed->enrolmentCount > 0) {
            $this->logger->info(
                'Removed enrolments of autoenrolled programme',
                ['programmeId' => $programme->id, 'enrolmentCount' => $freed->enrolmentCount],
            );
        }

        return $freed->releasedOrders;
    }

    /**
     * @param list<ReleasedOrder> $releasedOrders
     */
    public function notifyAutoenrolled(array $releasedOrders): void
    {
        $this->orderService->notifyReleased($releasedOrders, OrderReleaseCause::ProgrammeAutoenrolled);
    }

    public function deleteProgramme(Programme $programme): void
    {
        $deletedAt = DateTimeUtils::getDateTime();
        $freed = $this->programmeRepository->transactional(
            function () use ($programme, $deletedAt): FreedEnrolments {
                $programme->deletedAt = $deletedAt;
                $this->programmeRepository->persist($programme);

                return $this->freeAllEnrolments($programme, $deletedAt);
            },
        );

        $this->logger->info(
            'Deleted programme',
            ['programmeId' => $programme->id, 'enrolmentCount' => $freed->enrolmentCount],
        );
        $this->orderService->notifyReleased($freed->releasedOrders, OrderReleaseCause::ProgrammeDeleted);
    }

    public function saveEnrolmentWindow(Event $event, ?DateTimeImmutable $start, ?DateTimeImmutable $end): void
    {
        $event->programmeEnrolmentStart = $start;
        $event->programmeEnrolmentEnd = $end;
        $this->eventRepository->persist($event);
    }

    public function createSection(Event $event, string $name, ?string $description, bool $isRequired): bool
    {
        if ($this->programmeSectionRepository->findForEventByName($event, $name) !== null) {
            return false;
        }

        $section = new ProgrammeSection();
        $section->event = $event;
        $section->sortOrder = $this->programmeSectionRepository->getNextSortOrder($event);
        $this->fillSection($section, $name, $description, $isRequired);
        try {
            $this->programmeSectionRepository->persist($section);
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    public function updateSection(
        ProgrammeSection $section,
        string $name,
        ?string $description,
        bool $isRequired,
    ): bool {
        $namesake = $this->programmeSectionRepository->findForEventByName($section->event, $name);
        if ($namesake !== null && $namesake->id !== $section->id) {
            return false;
        }

        $previousName = $section->name;
        $previousDescription = $section->description;
        $previousIsRequired = $section->isRequired;
        $this->fillSection($section, $name, $description, $isRequired);
        try {
            $this->programmeSectionRepository->persist($section);
        } catch (UniqueConstraintViolationException) {
            $this->fillSection($section, $previousName, $previousDescription, $previousIsRequired);

            return false;
        }

        return true;
    }

    public function moveSection(ProgrammeSection $section, string $direction): void
    {
        $sections = $this->programmeSectionRepository->findForEvent($section->event);
        $position = $this->positionOf($sections, $section);
        $neighbourPosition = $direction === 'up' ? $position - 1 : $position + 1;
        if (isset($sections[$neighbourPosition]) === false) {
            return;
        }

        $sections[$position] = $sections[$neighbourPosition];
        $sections[$neighbourPosition] = $section;
        $this->programmeSectionRepository->transactional(function () use ($sections): void {
            foreach ($sections as $index => $orderedSection) {
                if ($orderedSection->sortOrder === $index) {
                    continue;
                }

                $orderedSection->sortOrder = $index;
                $this->programmeSectionRepository->persist($orderedSection);
            }
        });
    }

    private function freeAllEnrolments(Programme $programme, DateTimeImmutable $deletedAt): FreedEnrolments
    {
        return $this->programmeEnrolmentService->free(
            $this->programmeEnrolmentRepository->findActiveForProgramme($programme),
            $deletedAt,
        );
    }

    private function fillProgramme(Programme $programme, ProgrammeData $data): void
    {
        $programme->name = $data->name;
        $programme->description = $data->description;
        $programme->start = $data->start;
        $programme->end = $data->end;
        $programme->capacity = $data->capacity;
        $programme->isAutoenrolled = $data->isAutoenrolled;
        $programme->roles = $data->roles;
        $programme->subcamps = $data->subcamps;
        $programme->section = $data->section;
        $programme->programmePlace = $data->place;
        $programme->prices = $this->selectStoredPrices($programme->event, $data);
    }

    /**
     * @return array<string, int>
     */
    private function selectStoredPrices(Event $event, ProgrammeData $data): array
    {
        if ($event->eventType->isPaidProgrammesAllowed() === false) {
            return [];
        }

        return array_map(
            static fn (int $price): int => min($price, Programme::MAX_PRICE),
            $data->getUsablePrices(),
        );
    }

    private function fillSection(ProgrammeSection $section, string $name, ?string $description, bool $isRequired): void
    {
        $section->name = $name;
        $section->description = $description;
        $section->isRequired = $isRequired;
    }

    /**
     * @param list<ProgrammeSection> $sections
     */
    private function positionOf(array $sections, ProgrammeSection $section): int
    {
        foreach ($sections as $position => $candidate) {
            if ($candidate->id === $section->id) {
                return $position;
            }
        }

        throw new LogicException('Section ' . $section->id . ' is missing in its own event');
    }
}
