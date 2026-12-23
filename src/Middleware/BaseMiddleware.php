<?php

namespace kissj\Middleware;

use kissj\Event\Event;
use kissj\User\User;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Slim\Interfaces\RouteParserInterface;
use Slim\Psr7\Response as ResponsePsr7;
use Slim\Routing\RouteContext;

abstract class BaseMiddleware implements MiddlewareInterface
{
    protected const string AUTHORIZED_EVENT_ATTRIBUTE = 'authorizedEvent';
    protected const string API_CLIENT_ATTRIBUTE = 'apiClient';
    protected const string API_CLIENT_REFUSAL_ATTRIBUTE = 'apiClientRefusal';

    public function __invoke(Request $request, RequestHandler $handler): Response
    {
        return $this->process($request, $handler);
    }

    protected function getRouter(Request $request): RouteParserInterface
    {
        return RouteContext::fromRequest($request)->getRouteParser();
    }

    protected function createRedirectResponse(Request $request, string $routeName): Response
    {
        $parameters = [];
        $event = $this->tryGetEvent($request);
        if ($event instanceof Event) {
            $parameters['eventSlug'] = $event->slug;
        }
        $url = $this->getRouter($request)->urlFor($routeName, $parameters);

        return (new ResponsePsr7())->withHeader('Location', $url)->withStatus(302);
    }

    protected function createUnauthorizedResponse(?string $reason = null): Response
    {
        $response = (new ResponsePsr7())->withStatus(401);
        if ($reason !== null) {
            $response->getBody()->write('Unauthorized - ' . $reason);
        }

        return $response;
    }

    protected function tryGetEvent(Request $request): ?Event
    {
        /** @var Event|null $event */
        $event = $request->getAttribute('event');

        return $event;
    }

    /**
     * The event the request is scoped to: the one in its address, or the one its API key authorizes.
     */
    protected function tryGetScopedEvent(Request $request): ?Event
    {
        $authorizedEvent = $request->getAttribute(self::AUTHORIZED_EVENT_ATTRIBUTE);

        return $this->tryGetEvent($request) ?? ($authorizedEvent instanceof Event ? $authorizedEvent : null);
    }

    protected function tryGetUser(Request $request): ?User
    {
        /** @var User|null $user */
        $user = $request->getAttribute('user');

        return $user;
    }

    protected function getUser(Request $request): User
    {
        /** @var User $user */
        $user = $request->getAttribute('user');

        return $user;
    }
}
