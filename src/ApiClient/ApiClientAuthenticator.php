<?php

declare(strict_types=1);

namespace kissj\ApiClient;

use kissj\Application\DateTimeUtils;
use LogicException;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use ReflectionException;
use ReflectionMethod;
use Slim\Routing\RouteContext;

readonly class ApiClientAuthenticator
{
    private const string UNKNOWN_KEY = 'no event exists with this authorization';

    public function __construct(
        private ApiClientRepository $apiClientRepository,
        private LoggerInterface $logger,
    ) {
    }

    public function acceptsApiClients(ServerRequestInterface $request): bool
    {
        return $this->getAcceptedTypes($request) !== [];
    }

    public function authenticate(ServerRequestInterface $request): ApiClient
    {
        $acceptedTypes = $this->getAcceptedTypes($request);
        if ($acceptedTypes === []) {
            $this->logger->error('API client route has no AcceptsApiClients attribute');

            throw new ApiClientRefusedException('route accepts no api client');
        }

        $apiClients = array_values(array_filter(
            $this->apiClientRepository->findCurrentByKey($this->getKey($request), DateTimeUtils::getDateTime()),
            static fn (ApiClient $apiClient): bool => in_array($apiClient->clientType, $acceptedTypes, true),
        ));
        if ($apiClients === []) {
            throw new ApiClientRefusedException(self::UNKNOWN_KEY);
        }

        $matchedEventCount = count(array_unique(array_map(
            static fn (ApiClient $apiClient): int => $apiClient->event->id,
            $apiClients,
        )));
        if ($matchedEventCount > 1) {
            $this->logger->error(
                'API key matched several events, rejecting as ambiguous',
                ['matchedEventCount' => $matchedEventCount],
            );

            throw new ApiClientRefusedException(self::UNKNOWN_KEY);
        }

        if (count($apiClients) === 1) {
            return $apiClients[0];
        }

        return $this->findMedical($apiClients)
            ?? throw new LogicException('several api clients of one event match the key and none is medical');
    }

    /**
     * @return list<ApiClientType>
     */
    private function getAcceptedTypes(ServerRequestInterface $request): array
    {
        $callable = RouteContext::fromRequest($request)->getRoute()?->getCallable();
        if (is_string($callable) === false) {
            return [];
        }

        try {
            $method = ReflectionMethod::createFromMethodName($callable);
        } catch (ReflectionException $exception) {
            throw new LogicException('route callable is not a reflectable method', 0, $exception);
        }

        $attribute = $method->getAttributes(AcceptsApiClients::class)[0] ?? null;

        return $attribute?->newInstance()->types ?? [];
    }

    private function getKey(ServerRequestInterface $request): string
    {
        $authorizationHeader = $request->getHeader('Authorization');
        if ($authorizationHeader === []) {
            throw new ApiClientRefusedException('missing Authorization header');
        }

        $secret = $authorizationHeader[0];
        if (str_starts_with($secret, 'Bearer ') === false) {
            throw new ApiClientRefusedException('missing "Bearer " in Authorization header');
        }

        $key = substr($secret, 7);
        if ($key === '') {
            throw new ApiClientRefusedException('empty API key');
        }

        return $key;
    }

    /**
     * @param list<ApiClient> $apiClients
     */
    private function findMedical(array $apiClients): ?ApiClient
    {
        foreach ($apiClients as $apiClient) {
            if ($apiClient->clientType === ApiClientType::Medical) {
                return $apiClient;
            }
        }

        return null;
    }
}
