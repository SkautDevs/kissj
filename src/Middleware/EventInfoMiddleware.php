<?php

declare(strict_types=1);

namespace kissj\Middleware;

use kissj\ApiClient\ApiClientAuthenticator;
use kissj\ApiClient\ApiClientRefusedException;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Event\EventScope;
use kissj\Skautis\SkautisService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as ResponseHandler;
use Psr\Log\LoggerInterface;
use Slim\Routing\RouteContext;

/**
 * Finds the event of the request, by the slug in its address or by its API key, and scopes the request to it.
 * It refuses nothing: the middlewares of the route do, and LocalizationResolverMiddleware reads the event after it.
 */
class EventInfoMiddleware extends BaseMiddleware
{
    public function __construct(
        private readonly EventRepository $eventRepository,
        private readonly ApiClientAuthenticator $apiClientAuthenticator,
        private readonly EventScope $eventScope,
        private readonly SkautisService $skautisService,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function process(Request $request, ResponseHandler $handler): Response
    {
        $routeContext = RouteContext::fromRequest($request);
        $route = $routeContext->getRoute();

        $eventSlug = $route?->getArgument('eventSlug');
        $event = $this->eventRepository->findBySlug($eventSlug ?? '');

        $request = $request->withAttribute('event', $event);

        if ($event instanceof Event) {
            $this->eventScope->apply($event, $this->buildFullUrlLink($request, $event));

            if ($event->getEventType()->isLoginSkautisAllowed()) {
                $this->initSkautis($event);
            }
        } elseif ($this->apiClientAuthenticator->acceptsApiClients($request)) {
            $request = $this->withApiClient($request);
        }

        return $handler->handle($request);
    }

    private function withApiClient(Request $request): Request
    {
        try {
            $apiClient = $this->apiClientAuthenticator->authenticate($request);
        } catch (ApiClientRefusedException $exception) {
            return $request->withAttribute(self::API_CLIENT_REFUSAL_ATTRIBUTE, $exception);
        }

        $this->eventScope->apply($apiClient->event, $this->buildFullUrlLink($request, $apiClient->event));

        return $request
            ->withAttribute(self::AUTHORIZED_EVENT_ATTRIBUTE, $apiClient->event)
            ->withAttribute(self::API_CLIENT_ATTRIBUTE, $apiClient);
    }

    private function buildFullUrlLink(Request $request, Event $event): string
    {
        return $this->getRouter($request)->fullUrlFor(
            $request->getUri(),
            'landingPrettyUrl',
            ['eventSlug' => $event->slug],
        );
    }

    private function initSkautis(Event $event): void
    {
        if ($event->skautisAppId === '') {
            $this->logger->error(
                'Event has Skautis login enabled, but skautisAppId in DB is empty',
                ['eventSlug' => $event->slug],
            );

            return;
        }

        $this->skautisService->initSkautis($event->skautisAppId);
    }
}
