<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\ApiClient\ApiClientAuthenticator;
use kissj\ApiClient\ApiClientRefusedException;
use kissj\ApiClient\ApiClientType;
use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Middleware\ApiClientMiddleware;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use LogicException;
use Monolog\Level;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\App;
use Slim\Routing\RouteContext;
use Tests\AppTestCase;
use Tests\Support\UnattributedApiController;

class ApiClientAuthenticationTest extends AppTestCase
{
    private const string KEY = 'api-client-authentication-key';

    public function testKeyOfAcceptedTypeAuthorizesTheEventOfItsClient(): void
    {
        $app = $this->getTestApp();
        $event = $this->getSmallTestEvent($this->getService($app, EventRepository::class));
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Entry, self::KEY);

        $response = $app->handle($this->createEntryListRequest());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('test-event-small', $this->decodeJson($response)['eventSlug']);
    }

    public function testKeyOfAnotherTypeIsRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->getSmallTestEvent($this->getService($app, EventRepository::class));
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Event, self::KEY);

        $response = $app->handle($this->createEntryListRequest());

        $this->assertUnauthorized('no event exists with this authorization', $response);
    }

    public function testKeyOfEndedClientIsRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->getSmallTestEvent($this->getService($app, EventRepository::class));
        $this->createApiClientForTest(
            $app->getContainer(),
            $event,
            ApiClientType::Entry,
            self::KEY,
            DateTimeUtils::getDateTime('-1 minute'),
        );

        $response = $app->handle($this->createEntryListRequest());

        $this->assertUnauthorized('no event exists with this authorization', $response);
    }

    public function testKeyOfClientEndingLaterIsAccepted(): void
    {
        $app = $this->getTestApp();
        $event = $this->getSmallTestEvent($this->getService($app, EventRepository::class));
        $this->createApiClientForTest(
            $app->getContainer(),
            $event,
            ApiClientType::Entry,
            self::KEY,
            DateTimeUtils::getDateTime('+1 minute'),
        );

        $response = $app->handle($this->createEntryListRequest());

        self::assertSame(200, $response->getStatusCode());
    }

    public function testKeyOfSecurityAndMedicalClientOfOneEventCountsAsMedical(): void
    {
        $app = $this->getTestApp();
        $event = $this->getSmallTestEvent($this->getService($app, EventRepository::class));
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Security, self::KEY);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Medical, self::KEY);
        $participant = $this->createParticipantWithHealthData($app, $event);

        $response = $app->handle(
            $this->createApiRequest('/v3/vendor/participant/' . $participant->tieCode, self::KEY),
        );

        self::assertSame(200, $response->getStatusCode());
        $body = $this->decodeJson($response);
        self::assertIsString($body['participant']);
        $vendoredParticipant = json_decode($body['participant'], true);
        self::assertIsArray($vendoredParticipant);
        self::assertSame('Allergic to peanuts', $vendoredParticipant['physicalHealth']);
        self::assertSame('Antihistamine', $vendoredParticipant['medicaments']);
    }

    public function testKeyOfAcceptedTypesAtTwoEventsIsRefusedAndLogged(): void
    {
        $app = $this->getTestApp();
        $eventRepository = $this->getService($app, EventRepository::class);
        $event = $this->getSmallTestEvent($eventRepository);
        $otherEvent = $this->getTestSlugEvent($eventRepository);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Security, self::KEY);
        $this->createApiClientForTest($app->getContainer(), $otherEvent, ApiClientType::Medical, self::KEY);
        $this->expectLog(Level::Error, 'API key matched several events, rejecting as ambiguous');

        $response = $app->handle($this->createApiRequest('/v3/vendor/bearercheck', self::KEY, 'POST'));

        $this->assertUnauthorized('no event exists with this authorization', $response);
        $contexts = $this->getLoggedContexts('API key matched several events, rejecting as ambiguous');
        self::assertCount(1, $contexts);
        self::assertSame(2, $contexts[0]['matchedEventCount']);
    }

    public function testRouteWithoutAttributeAcceptsNoClient(): void
    {
        $app = $this->getTestApp();
        $event = $this->getSmallTestEvent($this->getService($app, EventRepository::class));
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Entry, self::KEY);
        $route = $app->getRouteCollector()->getNamedRoute('entry-list')
            ->setCallable(UnattributedApiController::class . '::handle');
        $request = $this->createApiRequest('/v3/entry/list', self::KEY)
            ->withAttribute(RouteContext::ROUTE, $route)
            ->withAttribute(RouteContext::ROUTE_PARSER, $app->getRouteCollector()->getRouteParser())
            ->withAttribute(
                RouteContext::ROUTING_RESULTS,
                $app->getRouteResolver()->computeRoutingResults('/v3/entry/list', 'GET'),
            );

        $this->expectLog(Level::Error, 'API client route has no AcceptsApiClients attribute');
        $this->expectException(ApiClientRefusedException::class);
        $this->expectExceptionMessage('route accepts no api client');

        $this->getService($app, ApiClientAuthenticator::class)->authenticate($request);
    }

    public function testGuardRefusesARequestNobodyLookedForAClientOf(): void
    {
        $app = $this->getTestApp();
        $handler = new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new LogicException('the guard let the request through');
            }
        };
        $this->expectLog(Level::Error, 'API client route has no AcceptsApiClients attribute');

        $response = $this->getService($app, ApiClientMiddleware::class)
            ->process($this->createApiRequest('/v3/entry/list', self::KEY), $handler);

        $this->assertUnauthorized('route accepts no api client', $response);
    }

    public function testARouteThatAcceptsNoClientLooksForNone(): void
    {
        $app = $this->getTestApp();
        $event = $this->getSmallTestEvent($this->getService($app, EventRepository::class));
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Entry, self::KEY);

        $response = $app->handle($this->createApiRequest('/v3/kissj/health', self::KEY));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([], $this->getLoggedContexts('API client route has no AcceptsApiClients attribute'));
    }

    private function createEntryListRequest(): ServerRequestInterface
    {
        return $this->createApiRequest('/v3/entry/list', self::KEY)->withQueryParams(['paidOnly' => '1']);
    }

    private function assertUnauthorized(string $reason, ResponseInterface $response): void
    {
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('Unauthorized - ' . $reason, (string)$response->getBody());
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createParticipantWithHealthData(App $app, Event $event): Participant
    {
        $participant = $this->createPaidIstOnEvent($app, $event, 'Medical');
        $participant->healthProblems = 'Allergic to peanuts';
        $participant->medicaments = 'Antihistamine';
        $this->getService($app, ParticipantRepository::class)->persist($participant);

        return $participant;
    }
}
