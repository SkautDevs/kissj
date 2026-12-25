<?php

declare(strict_types=1);

namespace Tests\Postgres;

use Closure;
use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantRole;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeEnrolmentRepository;
use kissj\Programme\ProgrammeEnrolmentService;
use kissj\Programme\ProgrammeRepository;
use kissj\Programme\ProgrammeSection;
use Psr\Container\ContainerInterface;
use Slim\App;

class ProgrammeEnrolmentRaceTest extends RaceTestCase
{
    private const string EVENT_SLUG = 'test-event-slug';

    public function testTwoParticipantsEnrolForTheLastPlace(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $programmeId = $this->createProgrammeId($app, 1);

        $outcomes = $this->raceBehindRowLock(
            $app,
            'programme',
            $programmeId,
            $this->enrol($this->createIstId($app, 'First'), $programmeId),
            $this->enrol($this->createIstId($app, 'Second'), $programmeId),
        );

        $this->assertOneSucceededOtherRefused('full', $outcomes);
        self::assertSame(1, $this->countActive($app, $programmeId));
    }

    public function testTwoParticipantsSwapIntoTheLastPlace(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $targetId = $this->createProgrammeId($app, 1);
        $oldIds = [$this->createProgrammeId($app, 5), $this->createProgrammeId($app, 5)];
        $istIds = [$this->createIstId($app, 'First'), $this->createIstId($app, 'Second')];
        $this->enrol($istIds[0], $oldIds[0])($app);
        $this->enrol($istIds[1], $oldIds[1])($app);

        $outcomes = $this->raceBehindRowLock(
            $app,
            'programme',
            $targetId,
            $this->swap($istIds[0], $targetId, $oldIds[0]),
            $this->swap($istIds[1], $targetId, $oldIds[1]),
        );

        $this->assertOneSucceededOtherRefused('full', $outcomes);
        self::assertSame(1, $this->countActive($app, $targetId));
        foreach ($outcomes as $index => $outcome) {
            self::assertSame(
                [$outcome->isSuccess() ? $targetId : $oldIds[$index]],
                $this->enrolledProgrammeIds($app, $istIds[$index]),
            );
        }
    }

    public function testTwoParticipantsSwapInOppositeDirections(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $lowerId = $this->createProgrammeId($app, 5);
        $higherId = $this->createProgrammeId($app, 5);
        $toLowerIstId = $this->createIstId($app, 'To lower');
        $toHigherIstId = $this->createIstId($app, 'To higher');
        $this->enrol($toLowerIstId, $higherId)($app);
        $this->enrol($toHigherIstId, $lowerId)($app);

        // without the ordered locks the second swap waits here with the higher programme locked, and the first
        // one asks for that programme as soon as it gets the lower one
        $outcomes = $this->raceBehindRowLock(
            $app,
            'programme',
            $lowerId,
            $this->swap($toLowerIstId, $lowerId, $higherId),
            $this->swap($toHigherIstId, $higherId, $lowerId),
        );

        self::assertTrue($outcomes[0]->isSuccess());
        self::assertTrue($outcomes[1]->isSuccess());
        self::assertSame([$lowerId], $this->enrolledProgrammeIds($app, $toLowerIstId));
        self::assertSame([$higherId], $this->enrolledProgrammeIds($app, $toHigherIstId));
    }

    public function testOneParticipantEnrolsInTwoOverlappingProgrammesWithCapacity(): void
    {
        $app = $this->getTestApp();
        $this->openProgrammeEnrolmentWindow($app);
        $section = $this->createProgrammeSection($app->getContainer(), $this->event($app), 'workshops', true);
        $programmeIds = [$this->createProgrammeId($app, 5, $section), $this->createProgrammeId($app, 5, $section)];
        $istId = $this->createIstId($app, 'Greedy');

        $outcomes = $this->raceBehindRowLock(
            $app,
            'participant',
            $istId,
            $this->enrol($istId, $programmeIds[0]),
            $this->enrol($istId, $programmeIds[1]),
        );

        $this->assertOneSucceededOtherRefused('conflict', $outcomes);
        self::assertSame(
            [$programmeIds[$outcomes[0]->isSuccess() ? 0 : 1]],
            $this->enrolledProgrammeIds($app, $istId),
        );
    }

    /**
     * @param list<WorkerOutcome> $outcomes
     */
    private function assertOneSucceededOtherRefused(string $refusal, array $outcomes): void
    {
        $refusals = array_column($outcomes, 'refusal');
        sort($refusals);

        self::assertSame([null, $refusal], $refusals);
    }

    /**
     * @return Closure(App<ContainerInterface>): null
     */
    private function enrol(int $participantId, int $programmeId): Closure
    {
        return function (App $app) use ($participantId, $programmeId): null {
            $this->getService($app, ProgrammeEnrolmentService::class)->enrol(
                $this->getService($app, ParticipantRepository::class)->getOneBy(['id' => $participantId]),
                $programmeId,
            );

            return null;
        };
    }

    /**
     * @return Closure(App<ContainerInterface>): null
     */
    private function swap(int $participantId, int $programmeId, int $withdrawFromId): Closure
    {
        return function (App $app) use ($participantId, $programmeId, $withdrawFromId): null {
            $this->getService($app, ProgrammeEnrolmentService::class)->swap(
                $this->getService($app, ParticipantRepository::class)->getOneBy(['id' => $participantId]),
                $programmeId,
                [$withdrawFromId],
            );

            return null;
        };
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function event(App $app): Event
    {
        return $this->getService($app, EventRepository::class)->getOneBy(['slug' => self::EVENT_SLUG]);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createIstId(App $app, string $nickname): int
    {
        return $this->createPaidIstOnEvent($app, $this->event($app), $nickname)->id;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createProgrammeId(App $app, int $capacity, ?ProgrammeSection $section = null): int
    {
        $event = $this->event($app);
        $programme = new Programme();
        $programme->event = $event;
        $programme->section = $section ?? $this->createProgrammeSection($app->getContainer(), $event);
        $programme->name = 'race';
        $programme->description = 'description';
        $programme->start = DateTimeUtils::getDateTime('2099-06-05 08:00');
        $programme->end = DateTimeUtils::getDateTime('2099-06-05 10:00');
        $programme->capacity = $capacity;
        $programme->isAutoenrolled = false;
        $programme->subcamps = [];
        $programme->roles = [ParticipantRole::Ist];
        $this->getService($app, ProgrammeRepository::class)->persist($programme);

        return $programme->id;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function countActive(App $app, int $programmeId): int
    {
        return $this->getService($app, ProgrammeEnrolmentRepository::class)->countActiveForProgramme(
            $this->getService($app, ProgrammeRepository::class)->get($programmeId),
        );
    }

    /**
     * @param App<ContainerInterface> $app
     * @return list<int>
     */
    private function enrolledProgrammeIds(App $app, int $participantId): array
    {
        return array_map(
            static fn (Programme $programme): int => $programme->id,
            $this->getService($app, ProgrammeRepository::class)->findActiveForParticipant(
                $this->getService($app, ParticipantRepository::class)->getOneBy(['id' => $participantId]),
            ),
        );
    }
}
