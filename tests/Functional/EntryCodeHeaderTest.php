<?php

declare(strict_types=1);

namespace Tests\Functional;

use DateTimeInterface;
use kissj\ApiClient\ApiClientType;
use kissj\Application\DateTimeUtils;
use kissj\Event\EventRepository;
use kissj\Participant\Participant;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\AppTestCase;

class EntryCodeHeaderTest extends AppTestCase
{
    private const string ENTRY_KEY = 'entry-header-test-key';

    public function testEntersPaidParticipantWithTheKeyInTheHeader(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createPaidParticipantWithEntryClient($app);

        $response = $app->handle($this->headerRequest((string)$participant->entryCode, self::ENTRY_KEY));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('"valid"', (string)$response->getBody());
    }

    public function testRefusesAnEntryCodeOfAnotherEvent(): void
    {
        $app = $this->getTestApp();
        $this->createPaidParticipantWithEntryClient($app);
        $otherEvent = $this->getSmallTestEvent($this->getService($app, EventRepository::class));
        $otherParticipant = $this->createPaidIstOnEvent($app, $otherEvent, 'Other');

        $response = $app->handle($this->headerRequest((string)$otherParticipant->entryCode, self::ENTRY_KEY));

        self::assertSame(403, $response->getStatusCode());
        self::assertStringContainsString('participant not found', (string)$response->getBody());
    }

    public function testRefusesAWrongKeyInTheHeader(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createPaidParticipantWithEntryClient($app);

        $response = $app->handle($this->headerRequest((string)$participant->entryCode, 'wrong-key'));

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('Unauthorized - no event exists with this authorization', (string)$response->getBody());
    }

    public function testRefusesAnEndedKeyInTheHeader(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createPaidParticipantWithEntryClient($app, DateTimeUtils::getDateTime('-1 day'));

        $response = $app->handle($this->headerRequest((string)$participant->entryCode, self::ENTRY_KEY));

        self::assertSame(401, $response->getStatusCode());
    }

    public function testRefusesARequestWithoutTheHeader(): void
    {
        $app = $this->getTestApp();
        $participant = $this->createPaidParticipantWithEntryClient($app);
        $request = (new ServerRequestFactory())->createServerRequest(
            'POST',
            '/v3/entry/code/' . $participant->entryCode,
        );

        $response = $app->handle($request);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame('Unauthorized - missing Authorization header', (string)$response->getBody());
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createPaidParticipantWithEntryClient(
        App $app,
        ?DateTimeInterface $validUntil = null,
    ): Participant {
        $event = $this->getService($app, EventRepository::class)->findBySlug('test-event-slug');
        self::assertNotNull($event);
        $this->mutateEventForTest($app->getContainer(), $event, ['maximalClosedIstsCount' => 100]);
        $this->createApiClientForTest($app->getContainer(), $event, ApiClientType::Entry, self::ENTRY_KEY, $validUntil);

        return $this->createPaidIstOnEvent($app, $event, 'Header');
    }

    private function headerRequest(string $entryCode, string $key): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('POST', '/v3/entry/code/' . $entryCode)
            ->withHeader('Authorization', 'Bearer ' . $key);
    }
}
