<?php

declare(strict_types=1);

namespace Tests\Unit\Telemetry\Sentry;

use kissj\Settings\Settings;
use Sentry\Client as SentryClient;
use Sentry\Options;

trait ProductionContainerDefinition
{
    /** @return array<string, mixed> */
    private function getProductionContainerDefinition(): array
    {
        return (new Settings())->getContainerDefinition(
            __DIR__ . '/../../../',
            'env.testing',
            __DIR__ . '/../../../temp',
        );
    }

    private function getProductionSentryOptions(): Options
    {
        $client = $this->getProductionContainerDefinition()[SentryClient::class] ?? null;
        self::assertInstanceOf(SentryClient::class, $client);

        return $client->getOptions();
    }
}
