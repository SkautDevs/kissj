<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\ApiClient\ApiClient;
use kissj\ApiClient\ApiClientRepository;
use kissj\ApiClient\ApiClientType;
use kissj\Application\DateTimeUtils;
use kissj\Event\EventRepository;
use RuntimeException;
use Tests\AppTestCase;

class AppTestCaseEventRestoreTest extends AppTestCase
{
    public function testMutatedEventFieldsAreRestored(): void
    {
        $app = $this->getTestApp();
        $container = $app->getContainer();
        if ($container === null) {
            throw new RuntimeException('app container not available');
        }
        $eventRepository = $this->getService($app, EventRepository::class);
        $event = $this->getSmallTestEvent($eventRepository);
        $originalContactEmail = $event->contactEmail;

        $this->mutateEventForTest($container, $event, ['contactEmail' => 'restore-check@example.com']);
        self::assertSame('restore-check@example.com', $eventRepository->get($event->id)->contactEmail);

        $this->restoreMutatedEventFields();

        self::assertSame($originalContactEmail, $eventRepository->get($event->id)->contactEmail);
    }

    public function testApiClientsAreRestoredOrDeleted(): void
    {
        $app = $this->getTestApp();
        $container = $app->getContainer();
        if ($container === null) {
            throw new RuntimeException('app container not available');
        }
        $event = $this->getSmallTestEvent($this->getService($app, EventRepository::class));
        $apiClientRepository = $this->getService($app, ApiClientRepository::class);
        $existing = new ApiClient();
        $existing->event = $event;
        $existing->clientType = ApiClientType::Entry;
        $existing->key = 'original-entry-key';
        $apiClientRepository->persist($existing);

        $this->createApiClientForTest(
            $container,
            $event,
            ApiClientType::Entry,
            'replaced-entry-key',
            DateTimeUtils::getDateTime('-1 minute'),
        );
        $this->createApiClientForTest($container, $event, ApiClientType::Entry, 'replaced-again-key');
        $inserted = $this->createApiClientForTest($container, $event, ApiClientType::Medical, 'inserted-key');

        $this->restoreApiClients();

        $restored = $apiClientRepository->findByEventAndType($event, ApiClientType::Entry);
        self::assertNotNull($restored);
        self::assertSame($existing->id, $restored->id);
        self::assertSame('original-entry-key', $restored->key);
        self::assertNull($restored->validUntil);
        self::assertNull($apiClientRepository->findOneBy(['id' => $inserted->id]));
    }
}
