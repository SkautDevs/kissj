<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Application\DateTimeUtils;
use kissj\Deal\DealService;
use kissj\Event\EventRepository;
use kissj\Participant\Ist\Ist;
use kissj\Participant\Ist\IstRepository;
use kissj\User\UserService;
use LeanMapper\Connection;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Slim\App;
use Tests\AppTestCase;

class DealTest extends AppTestCase
{
    private const string TEST_EVENT_SLUG = 'test-event-slug';
    private const string BASE_URL = '/v2/event/' . self::TEST_EVENT_SLUG;

    private ?ContainerInterface $containerForCleanup = null;

    protected function tearDown(): void
    {
        // the test database is shared, so revert the CEJ event type for following tests
        if ($this->containerForCleanup !== null) {
            $this->resetEventToDefault($this->containerForCleanup);
            $this->containerForCleanup = null;
        }

        parent::tearDown();
    }

    public function testCejDashboardDoesNotLinkToDealForms(): void
    {
        $app = $this->getTestApp();
        $container = $this->getContainer($app);
        $this->setCejEventType($container);
        $this->mutateEventForTest(
            $container,
            $this->getTestSlugEvent($this->getService($app, EventRepository::class)),
            ['endDay' => DateTimeUtils::getDateTime('+10 days')],
        );
        $ist = $this->createCejIst($container, 'deal-no-forms-test');

        $response = $this->loadDashboardAs($ist);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringNotContainsString('docs.google.com/forms', (string)$response->getBody());
        self::assertSame([], $this->getDealService($container)->getOfferedDeals($ist, 'http://localhost'));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function getContainer(App $app): ContainerInterface
    {
        $container = $app->getContainer();
        if ($container === null) {
            throw new RuntimeException('Container is null');
        }

        return $container;
    }

    private function setCejEventType(ContainerInterface $container): void
    {
        $this->containerForCleanup = $container;

        /** @var Connection $connection */
        $connection = $container->get(Connection::class);
        $connection->query(
            'UPDATE event SET event_type = %s WHERE slug = %s',
            'cej',
            self::TEST_EVENT_SLUG,
        );
    }

    private function createCejIst(ContainerInterface $container, string $emailPrefix): Ist
    {
        /** @var UserService $userService */
        $userService = $container->get(UserService::class);
        /** @var EventRepository $eventRepository */
        $eventRepository = $container->get(EventRepository::class);

        $event = $eventRepository->findBySlug(self::TEST_EVENT_SLUG);
        if ($event === null) {
            throw new RuntimeException('Test event not found');
        }

        // the test database is shared, so email must be unique across runs
        $email = $emailPrefix . '-' . bin2hex(random_bytes(4)) . '@example.com';
        $user = $userService->registerEmailUser($email, $event);
        $participant = $userService->createParticipantSetRole($user, 'ist');

        $istRepository = $this->getIstRepository($container);
        $ist = $istRepository->get($participant->id);
        $ist->firstName = 'Deal';
        $ist->lastName = 'Tester';
        $ist->email = $email;
        $istRepository->persist($ist);

        return $istRepository->get($ist->id);
    }

    private function getDealService(ContainerInterface $container): DealService
    {
        /** @var DealService $dealService */
        $dealService = $container->get(DealService::class);

        return $dealService;
    }

    private function getIstRepository(ContainerInterface $container): IstRepository
    {
        /** @var IstRepository $istRepository */
        $istRepository = $container->get(IstRepository::class);

        return $istRepository;
    }

    private function loadDashboardAs(Ist $ist): ResponseInterface
    {
        $_SESSION['user'] = ['id' => $ist->getUserButNotNull()->id];
        session_write_close();

        $app = $this->getTestApp(false);

        return $app->handle($this->createRequest(self::BASE_URL . '/participant/dashboard'));
    }
}
