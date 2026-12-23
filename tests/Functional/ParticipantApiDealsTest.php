<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\ApiClient\ApiClientType;
use kissj\Application\DateTimeUtils;
use kissj\Deal\DealService;
use kissj\Event\Event;
use kissj\Participant\Participant;
use kissj\User\UserStatus;
use LeanMapper\Connection;
use LogicException;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class ParticipantApiDealsTest extends AppTestCase
{
    private const string PATH = '/v3/participant/deals';
    private const string API_KEY = 'participant-api-deals-key';
    private const string NO_DEALS_EVENT_SLUG = 'participant-api-deals-no-deals-event';

    public function testDealsListWhoHasNotFinished(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeObrokEvent($app);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Paid);
        $opened = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $this->getService($app, DealService::class)->obtainDeal($opened, 'sfh');
        $finished = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $this->finishDeal($app, $finished);
        $this->createParticipantWithStatus($app, 'guest', $event, UserStatus::Paid);
        $dealRowsBefore = $this->countDealRows($app);

        $response = $app->handle($this->createApiRequest(self::PATH, self::API_KEY));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(
            ['deals' => [
                ['slug' => 'sfh', 'name' => 'Bezpečný skauting', 'participantIds' => [$leader->id, $opened->id]],
            ]],
            $this->decodeJson($response),
        );
        self::assertSame($dealRowsBefore, $this->countDealRows($app));
    }

    public function testDealNamesComeInTheLanguageTheRequestAsksFor(): void
    {
        $app = $this->getTestApp();
        $this->authorizeObrokEvent($app);

        $response = $app->handle(
            $this->createApiRequest(self::PATH, self::API_KEY)->withHeader('Accept-Language', 'en'),
        );

        self::assertSame(
            ['deals' => [['slug' => 'sfh', 'name' => 'Safe From Harm', 'participantIds' => []]]],
            $this->decodeJson($response),
        );
    }

    public function testADealMarkedDoneByAnAdminCounts(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeObrokEvent($app);
        $unfinished = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $marked = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $this->getService($app, DealService::class)->markAsDoneByAdmin($marked, 'sfh');

        self::assertSame([$unfinished->id], $this->readOnlyDealParticipantIds($app));
    }

    public function testADealEverybodyFinishedIsListedEmpty(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeObrokEvent($app);
        $this->finishDeal($app, $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid));

        self::assertSame([], $this->readOnlyDealParticipantIds($app));
    }

    public function testCancelledParticipantsAreNotListed(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeObrokEvent($app);
        $open = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Open);
        $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Cancelled);

        self::assertSame([$open->id], $this->readOnlyDealParticipantIds($app));
    }

    public function testParticipantsOfAnotherEventAreNotListed(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeObrokEvent($app);
        $own = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $otherEvent = $this->getTypedTestEvent($app, 'default', self::NO_DEALS_EVENT_SLUG);
        $this->createParticipantWithStatus($app, 'ist', $otherEvent, UserStatus::Paid);

        self::assertSame([$own->id], $this->readOnlyDealParticipantIds($app));
    }

    public function testAnEventTypeWithoutDealsAnswersAnEmptyList(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTypedTestEvent($app, 'default', self::NO_DEALS_EVENT_SLUG);
        $this->mutateEventForTest($app->getContainer(), $event, ['endDay' => DateTimeUtils::getDateTime('+10 days')]);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, self::API_KEY);
        $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);

        $response = $app->handle($this->createApiRequest(self::PATH, self::API_KEY));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"deals":[]}', (string)$response->getBody());
    }

    public function testAfterTheEventsLastDayThereAreNoDeals(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeObrokEvent($app);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);

        $this->mutateEventForTest($app->getContainer(), $event, ['endDay' => DateTimeUtils::getDateTime('today')]);
        self::assertSame([$ist->id], $this->readOnlyDealParticipantIds($app));

        $this->mutateEventForTest($app->getContainer(), $event, ['endDay' => DateTimeUtils::getDateTime('yesterday')]);
        $response = $app->handle($this->createApiRequest(self::PATH, self::API_KEY));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"deals":[]}', (string)$response->getBody());
    }

    public function testQueryCountDoesNotGrowWithParticipants(): void
    {
        $app = $this->getTestApp();
        $event = $this->authorizeObrokEvent($app);
        $queryCounter = $this->attachQueryCounter($app);
        $request = $this->createApiRequest(self::PATH, self::API_KEY);

        $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $queriesWithOneParticipant = $this->countQueriesOf($app, $queryCounter, $request);

        $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Paid);
        $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Open);
        $this->createParticipantWithStatus($app, 'ot', $event, UserStatus::Approved);
        $queriesWithFourParticipants = $this->countQueriesOf($app, $queryCounter, $request);

        self::assertCount(4, $this->readOnlyDealParticipantIds($app));
        self::assertSame($queriesWithOneParticipant, $queriesWithFourParticipants);
    }

    public function testMissingKeyIs401(): void
    {
        $app = $this->getTestApp();
        $this->authorizeObrokEvent($app);

        $response = $app->handle($this->createRequest(self::PATH));

        self::assertSame(401, $response->getStatusCode());
        self::assertStringStartsWith('Unauthorized', (string)$response->getBody());
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function authorizeObrokEvent(App $app): Event
    {
        $event = $this->getObrokTestEvent($app);
        $this->mutateEventForTest($app->getContainer(), $event, ['endDay' => DateTimeUtils::getDateTime('+10 days')]);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, self::API_KEY);

        return $event;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function finishDeal(App $app, Participant $participant): void
    {
        $dealService = $this->getService($app, DealService::class);
        $token = $dealService->obtainDeal($participant, 'sfh')->token
            ?? throw new LogicException('Obtained deal has no token');
        $dealService->complete($token);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function countDealRows(App $app): mixed
    {
        return $this->getService($app, Connection::class)->fetchSingle('SELECT COUNT(*) FROM deal');
    }

    /**
     * @param App<ContainerInterface> $app
     * @return array<mixed>
     */
    private function readOnlyDealParticipantIds(App $app): array
    {
        $response = $app->handle($this->createApiRequest(self::PATH, self::API_KEY));

        self::assertSame(200, $response->getStatusCode());
        $deals = $this->decodeJson($response)['deals'];
        self::assertIsArray($deals);
        self::assertCount(1, $deals);
        self::assertIsArray($deals[0]);
        self::assertSame('sfh', $deals[0]['slug']);
        self::assertIsArray($deals[0]['participantIds']);

        return $deals[0]['participantIds'];
    }
}
