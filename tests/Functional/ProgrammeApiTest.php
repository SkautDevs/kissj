<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\ApiClient\ApiClientType;
use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRole;
use kissj\Programme\Image\ProgrammeImage;
use kissj\Programme\Image\ProgrammeImageRepository;
use kissj\Programme\Place\ProgrammePlace;
use kissj\Programme\Place\ProgrammePlaceRepository;
use kissj\Programme\Place\ProgrammePlaceService;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeEnrolment;
use kissj\Programme\ProgrammeEnrolmentRepository;
use kissj\Programme\ProgrammeEnrolmentService;
use kissj\Programme\ProgrammeRepository;
use kissj\Programme\ProgrammeSection;
use kissj\Programme\ProgrammeSectionRepository;
use kissj\User\UserRepository;
use kissj\User\UserStatus;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Exception\HttpNotFoundException;
use Slim\Psr7\Uri;
use Tests\AppTestCase;

class ProgrammeApiTest extends AppTestCase
{
    private const string EVENT_SLUG = 'test-event-slug';
    private const string API_KEY = 'programme-api-test-key';
    private const string EMPTY_EVENT_SLUG = 'programme-api-empty-event';
    private const string EMPTY_EVENT_API_KEY = 'programme-api-empty-event-key';
    private const string OTHER_EVENT_SLUG = 'programme-api-other-event';
    private const string QUERY_COUNT_EVENT_SLUG = 'programme-api-query-count-event';
    private const string QUERY_COUNT_EVENT_API_KEY = 'programme-api-query-count-event-key';
    private const string PLACES_EVENT_SLUG = 'programme-api-places-event';
    private const string PLACES_EVENT_API_KEY = 'programme-api-places-event-key';
    private const string OCCUPANCY_EVENT_SLUG_PREFIX = 'programme-api-occupancy-';
    private const string OBROK_EVENT_API_KEY = 'programme-api-obrok-event-key';
    private const array OBROK_SUBCAMPS = [
        ['code' => 'orange', 'name' => 'Oranžový'],
        ['code' => 'green', 'name' => 'Zelený'],
        ['code' => 'purple', 'name' => 'Fialový'],
        ['code' => 'white', 'name' => 'Bílý'],
    ];

    public function testListIsEmptyForEventWithoutProgrammes(): void
    {
        $app = $this->getTestApp();
        $emptyEvent = $this->getTypedTestEvent($app, 'default', self::EMPTY_EVENT_SLUG);
        $this->createApiClientForTest(
            $app->getContainer(),
            $emptyEvent,
            ApiClientType::Event,
            self::EMPTY_EVENT_API_KEY,
        );

        $response = $app->handle($this->createApiRequest('/v3/programme/list', self::EMPTY_EVENT_API_KEY));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(
            '{"sections":[],"places":[],"subcamps":[],"programmes":[],"enrolment":{"start":null,"end":null}}',
            (string)$response->getBody(),
        );
    }

    public function testListCarriesTheEnrolmentWindow(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app);
        $this->mutateEventForTest($app->getContainer(), $event, [
            'programmeEnrolmentStart' => DateTimeUtils::getDateTime('2027-03-15 18:00:00'),
            'programmeEnrolmentEnd' => DateTimeUtils::getDateTime('2027-05-19 00:00:00'),
        ]);

        $body = $this->decodeJson($app->handle($this->createApiRequest('/v3/programme/list', self::API_KEY)));

        self::assertIsArray($body['enrolment']);
        self::assertSame('2027-03-15T18:00:00+01:00', $body['enrolment']['start']);
        self::assertSame('2027-05-19T00:00:00+02:00', $body['enrolment']['end']);
    }

    public function testListContainsSectionsInOrderAndProgrammesIncludingAutoenrolled(): void
    {
        $app = $this->getTestApp();
        $container = $app->getContainer();
        $event = $this->getAuthorizedEvent($app);
        $sectionRepository = $this->getService($app, ProgrammeSectionRepository::class);

        $firstCreated = $this->createProgrammeSection($container, $event, 'api list first created');
        $secondCreated = $this->createProgrammeSection($container, $event, 'api list second created');
        $firstCreated->sortOrder = 1001;
        $secondCreated->sortOrder = 1000;
        $secondCreated->description = '1. blok';
        $sectionRepository->persist($firstCreated);
        $sectionRepository->persist($secondCreated);

        $late = $this->createProgramme($app, $event, $firstCreated, 'api list late', '2027-06-03 10:00');
        $early = $this->createProgramme($app, $event, $secondCreated, 'api list early', '2027-06-03 08:00');
        $earlyTwin = $this->createProgramme($app, $event, $secondCreated, 'api list early twin', '2027-06-03 08:00');
        $autoenrolled = $this->createProgramme(
            $app,
            $event,
            $firstCreated,
            'api list autoenrolled',
            '2027-06-03 09:00',
            true,
        );
        $deleted = $this->createProgramme($app, $event, $firstCreated, 'api list deleted', '2027-06-03 09:00');
        $deleted->deletedAt = DateTimeUtils::getDateTime();
        $this->getService($app, ProgrammeRepository::class)->persist($deleted);

        $otherEvent = $this->getTypedTestEvent($app, 'default', self::OTHER_EVENT_SLUG);
        $foreign = $this->createProgramme(
            $app,
            $otherEvent,
            $this->createProgrammeSection($container, $otherEvent, 'api list foreign section'),
            'api list foreign',
            '2027-06-03 09:00',
        );

        $response = $app->handle($this->createApiRequest('/v3/programme/list', self::API_KEY));

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeJson($response);
        self::assertIsArray($body['sections']);
        self::assertIsArray($body['programmes']);

        $sectionIds = array_column($body['sections'], 'id');
        self::assertLessThan(
            array_search($firstCreated->id, $sectionIds, true),
            array_search($secondCreated->id, $sectionIds, true),
        );
        $sectionKey = array_search($secondCreated->id, $sectionIds, true);
        self::assertIsInt($sectionKey);
        self::assertSame([
            'id' => $secondCreated->id,
            'name' => 'api list second created',
            'description' => '1. blok',
            'isRequired' => false,
        ], $body['sections'][$sectionKey]);
        self::assertArrayNotHasKey('subtitle', $body['sections'][$sectionKey]);

        $programmeIds = array_column($body['programmes'], 'id');
        self::assertNotContains($deleted->id, $programmeIds);
        self::assertNotContains($foreign->id, $programmeIds);
        $ownIds = [$late->id, $early->id, $earlyTwin->id, $autoenrolled->id];
        $ownIdsInResponseOrder = array_values(array_filter(
            $programmeIds,
            static fn (mixed $id): bool => in_array($id, $ownIds, true),
        ));
        self::assertSame([$early->id, $earlyTwin->id, $autoenrolled->id, $late->id], $ownIdsInResponseOrder);

        $autoenrolledKey = array_search($autoenrolled->id, $programmeIds, true);
        self::assertIsInt($autoenrolledKey);
        self::assertSame([
            'id' => $autoenrolled->id,
            'name' => 'api list autoenrolled',
            'sectionId' => $firstCreated->id,
            'description' => "description of api list autoenrolled\nsecond line",
            'place' => '',
            'placeId' => null,
            'start' => '2027-06-03T09:00:00+02:00',
            'end' => '2027-06-03T11:00:00+02:00',
            'isAutoenrolled' => true,
            'isOpen' => false,
            'isPaid' => false,
            'targetRoles' => ['ist', 'guest'],
            'targetSubcamps' => [],
            'images' => [],
        ], $body['programmes'][$autoenrolledKey]);
    }

    public function testListSectionsCarryTheirRequiredFlag(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app);
        $required = $this->createProgrammeSection($app->getContainer(), $event, 'api required', true);
        $plain = $this->createProgrammeSection($app->getContainer(), $event, 'api plain');

        $body = $this->decodeJson($app->handle($this->createApiRequest('/v3/programme/list', self::API_KEY)));

        self::assertIsArray($body['sections']);
        $flags = [];
        foreach ($body['sections'] as $section) {
            self::assertIsArray($section);
            self::assertSame(['id', 'name', 'description', 'isRequired'], array_keys($section));
            self::assertIsInt($section['id']);
            $flags[$section['id']] = $section['isRequired'];
        }
        self::assertTrue($flags[$required->id]);
        self::assertFalse($flags[$plain->id]);
    }

    public function testListMarksAProgrammeWithoutCapacityAsOpen(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'api open section');
        $start = '2027-06-03 08:00';
        $open = $this->createProgramme($app, $event, $section, 'api open', $start, capacity: null);
        $capped = $this->createProgramme($app, $event, $section, 'api capped', $start, capacity: 10);
        $autoenrolled = $this->createProgramme($app, $event, $section, 'api fixed', $start, true, capacity: null);

        $body = $this->decodeJson($app->handle($this->createApiRequest('/v3/programme/list', self::API_KEY)));

        self::assertTrue($this->findListedProgramme($body, $open)['isOpen']);
        self::assertFalse($this->findListedProgramme($body, $capped)['isOpen']);
        self::assertFalse($this->findListedProgramme($body, $autoenrolled)['isOpen']);
    }

    public function testProgrammeCarriesItsTargetSubcamps(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'api subcamp section');
        $programme = $this->createProgramme($app, $event, $section, 'api subcamp programme', '2027-06-03 08:00');
        $programme->subcamps = ['orange', 'green'];
        $this->getService($app, ProgrammeRepository::class)->persist($programme);

        $response = $app->handle($this->createApiRequest('/v3/programme/list', self::API_KEY));

        self::assertSame(200, $response->getStatusCode());
        $listed = $this->findListedProgramme($this->decodeJson($response), $programme);
        self::assertSame(['orange', 'green'], $listed['targetSubcamps']);
    }

    public function testListCarriesEveryPlaceOfTheEventSortedByName(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTypedTestEvent($app, 'default', self::PLACES_EVENT_SLUG);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, self::PLACES_EVENT_API_KEY);
        $placeService = $this->getService($app, ProgrammePlaceService::class);
        $placeRepository = $this->getService($app, ProgrammePlaceRepository::class);

        $beta = $placeService->findOrCreateByName($event, 'beta');
        $beta->lat = 50.340847;
        $beta->lng = 15.935361;
        $placeRepository->persist($beta);
        $alpha = $placeService->findOrCreateByName($event, 'alpha');
        $gamma = $placeService->findOrCreateByName($event, 'gamma');
        $placeService->findOrCreateByName($this->getTypedTestEvent($app, 'default', self::OTHER_EVENT_SLUG), 'aaa');
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'api places section');
        $this->createProgramme($app, $event, $section, 'api places programme', '2027-06-03 09:00', place: $beta);
        $this->createProgramme($app, $event, $section, 'api places other', '2027-06-03 10:00', place: $alpha);

        $request = $this->createApiRequest('/v3/programme/list', self::PLACES_EVENT_API_KEY);

        $body = $this->decodeJson($app->handle($request));

        self::assertSame([
            ['id' => $alpha->id, 'name' => 'alpha', 'lat' => null, 'lng' => null],
            ['id' => $beta->id, 'name' => 'beta', 'lat' => 50.340847, 'lng' => 15.935361],
            ['id' => $gamma->id, 'name' => 'gamma', 'lat' => null, 'lng' => null],
        ], $body['places']);
    }

    public function testListCarriesTheEventsSubcampsWithCzechNames(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, self::OBROK_EVENT_API_KEY);

        $response = $app->handle($this->createApiRequest('/v3/programme/list', self::OBROK_EVENT_API_KEY));

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeJson($response);
        self::assertSame(['sections', 'places', 'subcamps', 'programmes', 'enrolment'], array_keys($body));
        self::assertSame(self::OBROK_SUBCAMPS, $body['subcamps']);
    }

    public function testListSubcampsComeInTheLanguageTheRequestAsksFor(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, self::OBROK_EVENT_API_KEY);

        $request = $this->createApiRequest('/v3/programme/list', self::OBROK_EVENT_API_KEY)
            ->withHeader('Accept-Language', 'en');
        $body = $this->decodeJson($app->handle($request));

        self::assertSame(
            [
                ['code' => 'orange', 'name' => 'Orange'],
                ['code' => 'green', 'name' => 'Green'],
                ['code' => 'purple', 'name' => 'Purple'],
                ['code' => 'white', 'name' => 'White'],
            ],
            $body['subcamps'],
        );
    }

    public function testListSubcampsComeInTheEventsFirstLanguageWhenItOffersNoneOfTheAskedOnes(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, self::OBROK_EVENT_API_KEY);

        $request = $this->createApiRequest('/v3/programme/list', self::OBROK_EVENT_API_KEY)
            ->withHeader('Accept-Language', 'de, fr;q=0.8');
        $body = $this->decodeJson($app->handle($request));

        self::assertSame(self::OBROK_SUBCAMPS, $body['subcamps']);
    }

    public function testAWrongKeyGetsNoEventAndTheNextRequestItsOwn(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, self::OBROK_EVENT_API_KEY);

        $refused = $app->handle($this->createApiRequest('/v3/programme/list', 'not-a-key-of-any-event'));
        $body = $this->decodeJson(
            $app->handle($this->createApiRequest('/v3/programme/list', self::OBROK_EVENT_API_KEY)),
        );

        self::assertSame(401, $refused->getStatusCode());
        self::assertSame(self::OBROK_SUBCAMPS, $body['subcamps']);
    }

    public function testListOfAnEventWithoutSubcampsCarriesAnEmptyList(): void
    {
        $app = $this->getTestApp();
        $this->getAuthorizedEvent($app);

        $body = $this->decodeJson($app->handle($this->createApiRequest('/v3/programme/list', self::API_KEY)));

        self::assertSame([], $body['subcamps']);
    }

    public function testProgrammeCarriesPlaceIdAndPlaceName(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app);
        $beta = $this->getService($app, ProgrammePlaceService::class)->findOrCreateByName($event, 'beta');
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'api place id section');
        $programme = $this->createProgramme($app, $event, $section, 'api place id', '2027-06-03 09:00', place: $beta);

        $listed = $this->findListedProgramme(
            $this->decodeJson($app->handle($this->createApiRequest('/v3/programme/list', self::API_KEY))),
            $programme,
        );

        self::assertSame('beta', $listed['place']);
        self::assertSame($beta->id, $listed['placeId']);
    }

    public function testImageUrlsFollowTheRequestScheme(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'api images section');
        $programme = $this->createProgramme($app, $event, $section, 'api images', '2027-06-03 09:00');
        $second = str_repeat('b', 32);
        $first = str_repeat('a', 32);
        $this->createImage($app, $programme, $second, '', 1);
        $this->createImage($app, $programme, $first, 'Stan', 0);
        $request = $this->createApiRequest('/v3/programme/list', self::API_KEY)
            ->withUri(new Uri('https', 'kissj.example', 443, '/v3/programme/list'));

        $listed = $this->findListedProgramme($this->decodeJson($app->handle($request)), $programme);

        self::assertSame([
            [
                'url' => 'https://kissj.example/v3/programme/image/' . $first,
                'thumbUrl' => 'https://kissj.example/v3/programme/image/' . $first . '/thumb',
                'alt' => 'Stan',
            ],
            [
                'url' => 'https://kissj.example/v3/programme/image/' . $second,
                'thumbUrl' => 'https://kissj.example/v3/programme/image/' . $second . '/thumb',
                'alt' => '',
            ],
        ], $listed['images']);
    }

    public function testImageUrlsAreHttpsWhenTheProxyForwardsHttps(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'api forwarded section');
        $programme = $this->createProgramme($app, $event, $section, 'api forwarded programme', '2027-06-03 08:00');
        $this->createImage($app, $programme, str_repeat('c', 32), '', 0);
        $request = $this->createApiRequest('/v3/programme/list', self::API_KEY)
            ->withUri(new Uri('http', 'kissj.example', 80, '/v3/programme/list'));

        $forwarded = $this->decodeJson($app->handle($request->withHeader('X-Forwarded-Proto', 'HTTPS, http')));
        $direct = $this->decodeJson($app->handle($request));

        $expectedUrl = 'https://kissj.example/v3/programme/image/' . str_repeat('c', 32);
        self::assertSame(
            [['url' => $expectedUrl, 'thumbUrl' => $expectedUrl . '/thumb', 'alt' => '']],
            $this->findListedProgramme($forwarded, $programme)['images'],
        );
        $plainUrl = 'http://kissj.example/v3/programme/image/' . str_repeat('c', 32);
        self::assertSame(
            [['url' => $plainUrl, 'thumbUrl' => $plainUrl . '/thumb', 'alt' => '']],
            $this->findListedProgramme($direct, $programme)['images'],
        );
    }

    public function testImageUrlsKeepANonStandardPortWhenForwardedAsHttps(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'api port section');
        $programme = $this->createProgramme($app, $event, $section, 'api port programme', '2027-06-03 08:00');
        $this->createImage($app, $programme, str_repeat('d', 32), '', 0);
        $request = $this->createApiRequest('/v3/programme/list', self::API_KEY)
            ->withUri(new Uri('http', 'kissj.example', 8080, '/v3/programme/list'))
            ->withHeader('X-Forwarded-Proto', 'https');

        $body = $this->decodeJson($app->handle($request));

        $expectedUrl = 'https://kissj.example:8080/v3/programme/image/' . str_repeat('d', 32);
        self::assertSame(
            [['url' => $expectedUrl, 'thumbUrl' => $expectedUrl . '/thumb', 'alt' => '']],
            $this->findListedProgramme($body, $programme)['images'],
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideIngressSchemeHeaders(): array
    {
        return [
            'X-Forwarded-Scheme' => ['X-Forwarded-Scheme'],
            'X-Scheme' => ['X-Scheme'],
        ];
    }

    #[DataProvider('provideIngressSchemeHeaders')]
    public function testImageUrlsAreHttpsWhenTheIngressSchemeHeaderSaysHttps(string $headerName): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'api ingress section');
        $programme = $this->createProgramme($app, $event, $section, 'api ingress programme', '2027-06-03 08:00');
        $this->createImage($app, $programme, str_repeat('e', 32), '', 0);
        $request = $this->createApiRequest('/v3/programme/list', self::API_KEY)
            ->withUri(new Uri('http', 'kissj.example', 80, '/v3/programme/list'))
            ->withHeader($headerName, 'https');

        $body = $this->decodeJson($app->handle($request));

        $expectedUrl = 'https://kissj.example/v3/programme/image/' . str_repeat('e', 32);
        self::assertSame(
            [['url' => $expectedUrl, 'thumbUrl' => $expectedUrl . '/thumb', 'alt' => '']],
            $this->findListedProgramme($body, $programme)['images'],
        );
    }

    public function testListQueryCountDoesNotGrowWithProgrammeCount(): void
    {
        $app = $this->getTestApp();
        $container = $app->getContainer();
        $event = $this->getTypedTestEvent($app, 'default', self::QUERY_COUNT_EVENT_SLUG);
        $this->createApiClientForTest($container, $event, ApiClientType::Event, self::QUERY_COUNT_EVENT_API_KEY);
        $sections = [
            $this->createProgrammeSection($container, $event, 'api query count first'),
            $this->createProgrammeSection($container, $event, 'api query count second'),
        ];
        $placeService = $this->getService($app, ProgrammePlaceService::class);
        $places = [
            $placeService->findOrCreateByName($event, 'api query count first place'),
            $placeService->findOrCreateByName($event, 'api query count second place'),
        ];
        $queryCounter = $this->attachQueryCounter($app);
        $request = $this->createApiRequest('/v3/programme/list', self::QUERY_COUNT_EVENT_API_KEY);

        foreach ([0, 1] as $index) {
            $programme = $this->createProgramme(
                $app,
                $event,
                $sections[$index],
                'api query count ' . $index,
                '2027-06-06 08:00',
                place: $places[$index],
            );
            $this->createImage($app, $programme, md5('api query count ' . $index), '', 0);
        }
        $queriesWithTwoProgrammes = $this->countQueriesOf($app, $queryCounter, $request);

        foreach ([2, 3, 4] as $index) {
            $programme = $this->createProgramme(
                $app,
                $event,
                $sections[$index % 2],
                'api query count ' . $index,
                '2027-06-06 09:00',
                place: $places[$index % 2],
            );
            $this->createImage($app, $programme, md5('api query count ' . $index), '', 0);
        }
        $queriesWithFiveProgrammes = $this->countQueriesOf($app, $queryCounter, $request);

        $response = $app->handle($request);
        self::assertSame(200, $response->getStatusCode());
        $programmes = $this->decodeJson($response)['programmes'];
        self::assertIsArray($programmes);
        self::assertCount(5, $programmes);
        self::assertSame($queriesWithTwoProgrammes, $queriesWithFiveProgrammes);
    }

    public function testOccupancyListsCapacityAndEnrolmentsOfEveryProgrammeOneCanEnrolIn(): void
    {
        $app = $this->getTestApp();
        $event = $this->createOccupancyEvent($app, 'counts');
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'api occupancy section');
        $later = $this->createProgramme($app, $event, $section, 'api occupancy later', '2027-06-06 10:00', capacity: 5);
        $earlier = $this->createProgramme(
            $app,
            $event,
            $section,
            'api occupancy earlier',
            '2027-06-06 08:00',
            capacity: 30,
        );
        $this->enrol($app, $earlier, $this->createPaidIstOnEvent($app, $event, 'First'));
        $this->enrol($app, $earlier, $this->createPaidIstOnEvent($app, $event, 'Second'));
        $this->getService($app, ProgrammeEnrolmentRepository::class)->softDelete(
            $this->enrol($app, $earlier, $this->createPaidIstOnEvent($app, $event, 'Withdrawn')),
            DateTimeUtils::getDateTime(),
        );

        $response = $app->handle($this->createOccupancyRequest('counts'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(['programmes' => [
            ['id' => $earlier->id, 'capacity' => 30, 'enrolled' => 2],
            ['id' => $later->id, 'capacity' => 5, 'enrolled' => 0],
        ]], $this->decodeJson($response));
    }

    public function testOccupancyLeavesOutAutoenrolledAndDeletedProgrammes(): void
    {
        $app = $this->getTestApp();
        $event = $this->createOccupancyEvent($app, 'left-out');
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'api occupancy left out section');
        $this->createProgramme($app, $event, $section, 'api occupancy autoenrolled', '2027-06-06 08:00', true);
        $deleted = $this->createProgramme($app, $event, $section, 'api occupancy deleted', '2027-06-06 08:00');
        $deleted->deletedAt = DateTimeUtils::getDateTime();
        $this->getService($app, ProgrammeRepository::class)->persist($deleted);
        $listed = $this->createProgramme($app, $event, $section, 'api occupancy listed', '2027-06-06 09:00');

        $response = $app->handle($this->createOccupancyRequest('left-out'));

        self::assertSame(
            ['programmes' => [['id' => $listed->id, 'capacity' => 10, 'enrolled' => 0]]],
            $this->decodeJson($response),
        );
    }

    public function testOccupancyLeavesOutOpenProgrammes(): void
    {
        $app = $this->getTestApp();
        $event = $this->createOccupancyEvent($app, 'open');
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'api occupancy open section');
        $this->createProgramme($app, $event, $section, 'api occupancy open', '2027-06-06 08:00', capacity: null);
        $listed = $this->createProgramme($app, $event, $section, 'api occupancy capped', '2027-06-06 09:00');

        $response = $app->handle($this->createOccupancyRequest('open'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(
            ['programmes' => [['id' => $listed->id, 'capacity' => 10, 'enrolled' => 0]]],
            $this->decodeJson($response),
        );
    }

    public function testOccupancyCountsAnAdminsAssignmentsAboveTheCapacity(): void
    {
        $app = $this->getTestApp();
        $event = $this->createOccupancyEvent($app, 'above-capacity');
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'api occupancy full section');
        $programme = $this->createProgramme(
            $app,
            $event,
            $section,
            'api occupancy full',
            '2027-06-06 08:00',
            capacity: 1,
        );
        $enrolmentService = $this->getService($app, ProgrammeEnrolmentService::class);
        $enrolmentService->adminAssign($programme, $this->createPaidIstOnEvent($app, $event, 'First'));
        $enrolmentService->adminAssign($programme, $this->createPaidIstOnEvent($app, $event, 'Second'));

        $response = $app->handle($this->createOccupancyRequest('above-capacity'));

        self::assertSame(
            ['programmes' => [['id' => $programme->id, 'capacity' => 1, 'enrolled' => 2]]],
            $this->decodeJson($response),
        );
    }

    public function testOccupancyOfAnEventWithoutProgrammesIsEmpty(): void
    {
        $app = $this->getTestApp();
        $this->createOccupancyEvent($app, 'empty');

        $response = $app->handle($this->createOccupancyRequest('empty'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('{"programmes":[]}', (string)$response->getBody());
    }

    public function testOccupancyIsScopedToTheKeysEvent(): void
    {
        $app = $this->getTestApp();
        $container = $app->getContainer();
        $event = $this->createOccupancyEvent($app, 'own');
        $otherEvent = $this->createOccupancyEvent($app, 'foreign');
        $own = $this->createProgramme(
            $app,
            $event,
            $this->createProgrammeSection($container, $event, 'api occupancy own section'),
            'api occupancy own',
            '2027-06-06 08:00',
        );
        $foreign = $this->createProgramme(
            $app,
            $otherEvent,
            $this->createProgrammeSection($container, $otherEvent, 'api occupancy foreign section'),
            'api occupancy foreign',
            '2027-06-06 08:00',
        );
        $this->enrol($app, $foreign, $this->createPaidIstOnEvent($app, $otherEvent, 'Foreign'));

        self::assertSame(
            ['programmes' => [['id' => $own->id, 'capacity' => 10, 'enrolled' => 0]]],
            $this->decodeJson($app->handle($this->createOccupancyRequest('own'))),
        );
        self::assertSame(
            ['programmes' => [['id' => $foreign->id, 'capacity' => 10, 'enrolled' => 1]]],
            $this->decodeJson($app->handle($this->createOccupancyRequest('foreign'))),
        );
    }

    public function testOccupancyWithoutAKeyIs401(): void
    {
        $app = $this->getTestApp();

        $response = $app->handle($this->createRequest('/v3/programme/occupancy'));

        self::assertSame(401, $response->getStatusCode());
        self::assertStringStartsWith('Unauthorized', (string)$response->getBody());
    }

    public function testOccupancyQueryCountDoesNotGrowWithProgrammeCount(): void
    {
        $app = $this->getTestApp();
        $event = $this->createOccupancyEvent($app, 'query-count');
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'api occupancy query count section');
        $participant = $this->createPaidIstOnEvent($app, $event, 'Counted');
        $queryCounter = $this->attachQueryCounter($app);
        $request = $this->createOccupancyRequest('query-count');

        foreach ([0, 1] as $index) {
            $name = 'api occupancy query count ' . $index;
            $programme = $this->createProgramme($app, $event, $section, $name, '2027-06-06 08:00');
            $this->enrol($app, $programme, $participant);
        }
        $queriesWithTwoProgrammes = $this->countQueriesOf($app, $queryCounter, $request);

        foreach ([2, 3, 4] as $index) {
            $name = 'api occupancy query count ' . $index;
            $programme = $this->createProgramme($app, $event, $section, $name, '2027-06-06 09:00');
            $this->enrol($app, $programme, $participant);
        }
        $queriesWithFiveProgrammes = $this->countQueriesOf($app, $queryCounter, $request);

        $response = $app->handle($request);
        self::assertSame(200, $response->getStatusCode());
        $programmes = $this->decodeJson($response)['programmes'];
        self::assertIsArray($programmes);
        self::assertCount(5, $programmes);
        self::assertSame($queriesWithTwoProgrammes, $queriesWithFiveProgrammes);
    }

    public function testProgrammeParticipantsQueryCountDoesNotGrowWithParticipants(): void
    {
        $app = $this->getTestApp();
        $container = $app->getContainer();
        $event = $this->getTypedTestEvent($app, 'default', self::QUERY_COUNT_EVENT_SLUG);
        $this->createApiClientForTest($container, $event, ApiClientType::Event, self::QUERY_COUNT_EVENT_API_KEY);
        $section = $this->createProgrammeSection($container, $event, 'api participants query count');
        $programme = $this->createProgramme($app, $event, $section, 'api participants count', '2027-06-08 08:00');
        $queryCounter = $this->attachQueryCounter($app);
        $request = $this->createApiRequest(
            '/v3/programme/' . $programme->id . '/participants',
            self::QUERY_COUNT_EVENT_API_KEY,
        );

        foreach ([0, 1] as $index) {
            $this->enrol($app, $programme, $this->createPaidIstOnEvent($app, $event, 'Counted ' . $index));
        }
        $queriesWithTwoParticipants = $this->countQueriesOf($app, $queryCounter, $request);

        foreach ([2, 3, 4] as $index) {
            $this->enrol($app, $programme, $this->createPaidIstOnEvent($app, $event, 'Counted ' . $index));
        }
        $queriesWithFiveParticipants = $this->countQueriesOf($app, $queryCounter, $request);

        $response = $app->handle($request);
        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeJson($response);
        self::assertArrayNotHasKey('tieCodes', $body);
        $participantIds = $body['participantIds'];
        self::assertIsArray($participantIds);
        self::assertCount(5, $participantIds);
        self::assertContainsOnlyInt($participantIds);
        self::assertSame($queriesWithTwoParticipants, $queriesWithFiveParticipants);
    }

    public function testPatrolMemberIsListedAmongParticipants(): void
    {
        $app = $this->getTestApp();
        $container = $app->getContainer();
        $event = $this->getAuthorizedEvent($app);
        $section = $this->createProgrammeSection($container, $event, 'api patrol section');
        $programme = $this->createProgramme($app, $event, $section, 'api patrol programme', '2027-06-09 08:00');
        $member = $this->createPatrolMemberOnEvent($app, $event, 'Vlk');
        $this->enrol($app, $programme, $member);

        $participantsResponse = $app->handle($this->createApiRequest(
            '/v3/programme/' . $programme->id . '/participants',
            self::API_KEY,
        ));

        self::assertSame(200, $participantsResponse->getStatusCode());
        self::assertSame(['participantIds' => [$member->id]], $this->decodeJson($participantsResponse));
    }

    public function testPatrolMemberOfCancelledLeaderIsNotListed(): void
    {
        $app = $this->getTestApp();
        $container = $app->getContainer();
        $event = $this->getAuthorizedEvent($app);
        $section = $this->createProgrammeSection($container, $event, 'api cancelled patrol section');
        $programme = $this->createProgramme($app, $event, $section, 'api cancelled patrol', '2027-06-09 10:00');
        $member = $this->createPatrolMemberOnEvent($app, $event, 'Liška');
        $this->enrol($app, $programme, $member);
        $this->cancel($app, $member);

        $participantsResponse = $app->handle($this->createApiRequest(
            '/v3/programme/' . $programme->id . '/participants',
            self::API_KEY,
        ));

        self::assertSame(200, $participantsResponse->getStatusCode());
        self::assertSame(['participantIds' => []], $this->decodeJson($participantsResponse));
    }

    public function testProgrammeParticipantsReturnsParticipantIds(): void
    {
        $app = $this->getTestApp();
        $container = $app->getContainer();
        $event = $this->getAuthorizedEvent($app);
        $section = $this->createProgrammeSection($container, $event, 'api participants section');
        $programme = $this->createProgramme($app, $event, $section, 'api participants', '2027-06-05 08:00');

        $first = $this->createPaidIstOnEvent($app, $event, 'First');
        $second = $this->createPaidIstOnEvent($app, $event, 'Second');
        $removed = $this->createPaidIstOnEvent($app, $event, 'Removed');
        $this->enrol($app, $programme, $second);
        $this->enrol($app, $programme, $first);
        $this->getService($app, ProgrammeEnrolmentRepository::class)
            ->softDelete($this->enrol($app, $programme, $removed), DateTimeUtils::getDateTime());

        $response = $app->handle($this->createApiRequest(
            '/v3/programme/' . $programme->id . '/participants',
            self::API_KEY,
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['participantIds' => [$first->id, $second->id]], $this->decodeJson($response));
    }

    public function testProgrammeParticipantsExcludesCancelledParticipants(): void
    {
        $app = $this->getTestApp();
        $container = $app->getContainer();
        $event = $this->getAuthorizedEvent($app);
        $section = $this->createProgrammeSection($container, $event, 'api participants cancelled section');
        $programme = $this->createProgramme($app, $event, $section, 'api participants cancelled', '2027-06-05 08:00');

        $active = $this->createPaidIstOnEvent($app, $event, 'Active');
        $cancelled = $this->createPaidIstOnEvent($app, $event, 'Cancelled');
        $this->enrol($app, $programme, $active);
        $this->enrol($app, $programme, $cancelled);
        $this->cancel($app, $cancelled);

        $response = $app->handle($this->createApiRequest(
            '/v3/programme/' . $programme->id . '/participants',
            self::API_KEY,
        ));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['participantIds' => [$active->id]], $this->decodeJson($response));
    }

    public function testProgrammeParticipantsOfUnknownOrForeignProgrammeIs404(): void
    {
        $app = $this->getTestApp();
        $container = $app->getContainer();
        $event = $this->getAuthorizedEvent($app);
        $section = $this->createProgrammeSection($container, $event, 'api participants 404 section');
        $deleted = $this->createProgramme($app, $event, $section, 'api participants deleted', '2027-06-05 08:00');
        $deleted->deletedAt = DateTimeUtils::getDateTime();
        $this->getService($app, ProgrammeRepository::class)->persist($deleted);

        $otherEvent = $this->getTypedTestEvent($app, 'default', self::OTHER_EVENT_SLUG);
        $foreign = $this->createProgramme(
            $app,
            $otherEvent,
            $this->createProgrammeSection($container, $otherEvent, 'api participants foreign section'),
            'api participants foreign',
            '2027-06-05 08:00',
        );

        foreach ([$deleted->id, $foreign->id, 999999] as $programmeId) {
            $response = $app->handle($this->createApiRequest(
                '/v3/programme/' . $programmeId . '/participants',
                self::API_KEY,
            ));

            self::assertSame(404, $response->getStatusCode(), (string)$programmeId);
            self::assertSame('', (string)$response->getBody(), (string)$programmeId);
        }
    }

    public function testListSendsAHalfSetEnrolmentWindowAsItIs(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app);
        $this->mutateEventForTest($app->getContainer(), $event, [
            'programmeEnrolmentStart' => DateTimeUtils::getDateTime('2027-03-15 18:00:00'),
            'programmeEnrolmentEnd' => null,
        ]);

        $body = $this->decodeJson($app->handle($this->createApiRequest('/v3/programme/list', self::API_KEY)));

        self::assertSame(['start' => '2027-03-15T18:00:00+01:00', 'end' => null], $body['enrolment']);
    }

    public function testTheTieReadIsGone(): void
    {
        $app = $this->getTestApp();
        $event = $this->getAuthorizedEvent($app);
        $participant = $this->createPaidIstOnEvent($app, $event, 'Gone');

        // Slim's 404 for a route that does not exist reaches the test as its exception
        $this->expectException(HttpNotFoundException::class);
        $app->handle($this->createApiRequest(
            '/v3/programme/participant/tie/' . $participant->tieCode,
            self::API_KEY,
        ));
    }

    public function testMissingKeyIs401(): void
    {
        $app = $this->getTestApp();
        $this->getAuthorizedEvent($app);

        $response = $app->handle($this->createRequest('/v3/programme/list'));

        self::assertSame(401, $response->getStatusCode());
        self::assertStringStartsWith('Unauthorized', (string)$response->getBody());
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function getAuthorizedEvent(App $app): Event
    {
        $event = $this->getService($app, EventRepository::class)->findBySlug(self::EVENT_SLUG)
            ?? throw new LogicException('seeded event ' . self::EVENT_SLUG . ' not found');
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, self::API_KEY);

        return $event;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createOccupancyEvent(App $app, string $name): Event
    {
        $slug = self::OCCUPANCY_EVENT_SLUG_PREFIX . $name;
        $event = $this->getTypedTestEvent($app, 'default', $slug);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, $slug . '-key');

        return $event;
    }

    private function createOccupancyRequest(string $eventName): ServerRequestInterface
    {
        return $this->createApiRequest(
            '/v3/programme/occupancy',
            self::OCCUPANCY_EVENT_SLUG_PREFIX . $eventName . '-key',
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createProgramme(
        App $app,
        Event $event,
        ProgrammeSection $section,
        string $name,
        string $start,
        bool $isAutoenrolled = false,
        ?ProgrammePlace $place = null,
        ?int $capacity = 10,
    ): Programme {
        $programme = new Programme();
        $programme->name = $name;
        $programme->description = 'description of ' . $name . "\nsecond line";
        $programme->start = DateTimeUtils::getDateTime($start);
        $programme->end = DateTimeUtils::getDateTime($start . ' +2 hours');
        $programme->capacity = $capacity;
        $programme->isAutoenrolled = $isAutoenrolled;
        $programme->event = $event;
        $programme->section = $section;
        $programme->roles = [ParticipantRole::Ist, ParticipantRole::Guest];
        $programme->programmePlace = $place;
        $this->getService($app, ProgrammeRepository::class)->persist($programme);

        return $programme;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createImage(App $app, Programme $programme, string $filename, string $alt, int $sortOrder): void
    {
        $image = new ProgrammeImage();
        $image->programme = $programme;
        $image->filename = $filename;
        $image->thumbFilename = null;
        $image->alt = $alt;
        $image->sortOrder = $sortOrder;
        $this->getService($app, ProgrammeImageRepository::class)->persist($image);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<mixed>
     */
    private function findListedProgramme(array $body, Programme $programme): array
    {
        self::assertIsArray($body['programmes']);
        $key = array_search($programme->id, array_column($body['programmes'], 'id'), true);
        self::assertIsInt($key);
        $listed = $body['programmes'][$key];
        self::assertIsArray($listed);

        return $listed;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function enrol(App $app, Programme $programme, Participant $participant): ProgrammeEnrolment
    {
        $enrolment = new ProgrammeEnrolment();
        $enrolment->programme = $programme;
        $enrolment->participant = $participant;
        $this->getService($app, ProgrammeEnrolmentRepository::class)->persist($enrolment);

        return $enrolment;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function cancel(App $app, Participant $participant): void
    {
        $user = $participant->getUserButNotNull();
        $user->status = UserStatus::Cancelled;
        $this->getService($app, UserRepository::class)->persist($user);
    }

}
