<?php

declare(strict_types=1);

namespace Tests\Postgres;

use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Order\OrderService;
use kissj\Order\ParticipantOrderRepository;
use kissj\Participant\ParticipantRole;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeEnrolmentService;
use kissj\Programme\ProgrammeRepository;
use Psr\Container\ContainerInterface;
use Slim\App;

class ExpiredOrderTest extends PostgresTestCase
{
    private const string EVENT_SLUG = 'test-event-slug';

    public function testOnlyAnExpiredOrderWithoutANewerEnrolmentIsFound(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $released = $this->createProgramme($app, $event, '2099-06-05 08:00');
        $enrolledAgain = $this->createProgramme($app, $event, '2099-06-06 08:00');
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $enrolmentService = $this->getService($app, ProgrammeEnrolmentService::class);
        $orderRepository = $this->getService($app, ParticipantOrderRepository::class);
        $enrolmentService->enrol($ist, $released->id, 150);
        $releasedOrder = $this->ordersOf($app, $event)[0];
        $enrolmentService->enrol($ist, $enrolledAgain->id, 150);
        self::assertSame(
            2,
            $this->getService($app, OrderService::class)->expireDue($event, DateTimeUtils::getDateTime('+30 days')),
        );
        self::assertCount(2, $orderRepository->findExpiredForParticipant($ist));

        $enrolmentService->enrol($ist, $enrolledAgain->id, 150);
        $enrolmentService->withdraw($ist, $enrolledAgain->id);

        $expired = $orderRepository->findExpiredForParticipant($ist);
        self::assertCount(1, $expired);
        self::assertSame($releasedOrder->id, $expired[0]->id);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function prepareEvent(App $app): Event
    {
        $this->setEventType($app->getContainer(), 'navigamus', self::EVENT_SLUG);
        $this->openProgrammeEnrolmentWindow($app, self::EVENT_SLUG);
        $event = $this->getService($app, EventRepository::class)->getOneBy(['slug' => self::EVENT_SLUG]);
        $this->initializeMailerSettings($app, $event);

        return $event;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createProgramme(App $app, Event $event, string $start): Programme
    {
        $programme = new Programme();
        $programme->event = $event;
        $programme->section = $this->createProgrammeSection($app->getContainer(), $event);
        $programme->name = 'expired order';
        $programme->description = 'description';
        $programme->start = DateTimeUtils::getDateTime($start);
        $programme->end = DateTimeUtils::getDateTime($start . ' +2 hours');
        $programme->capacity = 5;
        $programme->isAutoenrolled = false;
        $programme->subcamps = [];
        $programme->roles = [ParticipantRole::Ist];
        $programme->prices = ['ist' => 150];
        $this->getService($app, ProgrammeRepository::class)->persist($programme);

        return $programme;
    }
}
