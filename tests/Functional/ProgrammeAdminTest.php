<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantRole;
use kissj\Participant\ParticipantService;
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
use kissj\User\LoginToken;
use kissj\User\LoginTokenRepository;
use kissj\User\User;
use kissj\User\UserRepository;
use kissj\User\UserRole;
use kissj\User\UserService;
use kissj\User\UserStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Slim\App;
use Symfony\Contracts\Translation\TranslatorInterface;
use Tests\AppTestCase;
use Tests\Support\FollowedRequest;

class ProgrammeAdminTest extends AppTestCase
{
    private const string TEST_EVENT_SLUG = 'test-event-slug';

    public function testAdminCreatesEditsAndDeletesProgramme(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'programme-admin@example.com');
        $workshops = $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'workshops', true);
        $games = $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'games');

        $uniqueName = 'created via admin ' . bin2hex(random_bytes(4));
        $responseCreate = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/new',
            'POST',
            [
                'name' => $uniqueName,
                'description' => 'desc',
                'newPlaceName' => 'tent A',
                'start' => '2027-06-05T10:00',
                'end' => '2027-06-05T12:00',
                'capacity' => '15',
                'sectionId' => (string)$workshops->id,
                'roles' => ['ist', 'tl'],
            ],
        ));
        self::assertSame(302, $responseCreate->getStatusCode());

        // the overview and create-form templates are rendered here (same already-logged-in
        // $app) rather than in a dedicated test, to avoid opening extra Postgres connections
        // against the shared, connection-limited test database
        $responseOverview = $app->handle($this->createRequest('/v2/event/test-event-slug/admin/programmes'));
        self::assertSame(200, $responseOverview->getStatusCode());
        $responseNewForm = $app->handle($this->createRequest('/v2/event/test-event-slug/admin/programmes/new'));
        self::assertSame(200, $responseNewForm->getStatusCode());

        $programmeRepository = $this->getService($app, ProgrammeRepository::class);
        $eventRepository = $this->getService($app, EventRepository::class);
        $event = $eventRepository->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $programme = $this->findByName($programmeRepository, $event, $uniqueName);

        self::assertNotNull($programme);
        self::assertSame($uniqueName, $programme->name);
        self::assertSame(15, $programme->capacity);
        self::assertFalse($programme->isAutoenrolled);
        self::assertSame($workshops->id, $programme->section->id);
        self::assertCount(2, $programme->roles);

        $responseEdit = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/edit',
            'POST',
            [
                'name' => $uniqueName . ' renamed',
                'description' => 'desc',
                'newPlaceName' => 'tent B',
                'start' => '2027-06-05T10:00',
                'end' => '2027-06-05T12:00',
                'capacity' => '5',
                'sectionId' => (string)$games->id,
                'isAutoenrolled' => '1',
                'roles' => ['ist'],
            ],
        ));
        self::assertSame(302, $responseEdit->getStatusCode());

        $responseEditForm = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/edit',
        ));
        self::assertSame(200, $responseEditForm->getStatusCode());

        $reloaded = $programmeRepository->getActiveById($programme->id, $event);
        self::assertSame($uniqueName . ' renamed', $reloaded->name);
        self::assertSame(5, $reloaded->capacity);
        self::assertTrue($reloaded->isAutoenrolled);
        self::assertSame($games->id, $reloaded->section->id);
        self::assertCount(1, $reloaded->roles);

        $responseDelete = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/delete',
            'POST',
        ));
        self::assertSame(302, $responseDelete->getStatusCode());

        $this->expectException(\RuntimeException::class);
        $programmeRepository->getActiveById($programme->id, $event);
    }

    public function testGivingACapacityWarnsAboutOverlappingHolders(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'programme-capacity-admin@example.com');
        $event = $this->getEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'stays not required');
        $limited = $this->createProgramme($app, 'limited', $section, 5);
        $otherLimited = $this->createProgramme($app, 'also limited', $section, 5);
        $open = $this->createProgramme($app, 'gets a capacity', $section, null);
        $otherOpen = $this->createProgramme($app, 'stays open', $section, null);
        $deleted = $this->createProgramme($app, 'deleted', $section, 5);
        $afternoon = $this->createProgramme($app, 'afternoon', $section, 5);
        $programmeRepository = $this->getService($app, ProgrammeRepository::class);
        $afternoon->start = DateTimeUtils::getDateTime('2027-06-05 12:00');
        $afternoon->end = DateTimeUtils::getDateTime('2027-06-05 14:00');
        $programmeRepository->persist($afternoon);
        $service = $this->getService($app, ProgrammeEnrolmentService::class);

        $doubleBooked = $this->createPaidIstWithEmail($app, 'double-booked@example.com');
        $service->adminAssign($limited, $doubleBooked);
        $service->adminAssign($open, $doubleBooked);

        $withoutConflict = $this->createPaidIstWithEmail($app, 'without-conflict@example.com');
        $service->adminAssign($open, $withoutConflict);
        $service->adminAssign($otherOpen, $withoutConflict);
        $service->adminAssign($deleted, $withoutConflict);
        $service->adminAssign($afternoon, $withoutConflict);
        $service->adminAssign($limited, $withoutConflict);
        $service->adminRemove($limited, $withoutConflict);
        $deleted->deletedAt = DateTimeUtils::getDateTime();
        $programmeRepository->persist($deleted);

        $conflictElsewhere = $this->createPaidIstWithEmail($app, 'conflict-elsewhere@example.com');
        $service->adminAssign($limited, $conflictElsewhere);
        $service->adminAssign($otherLimited, $conflictElsewhere);

        $cancelled = $this->createPaidIstWithEmail($app, 'cancelled-holder@example.com');
        $service->adminAssign($limited, $cancelled);
        $service->adminAssign($open, $cancelled);
        $userRepository = $this->getService($app, UserRepository::class);
        $cancelledUser = $userRepository->get($cancelled->getUserButNotNull()->id);
        $cancelledUser->status = UserStatus::Cancelled;
        $userRepository->persist($cancelledUser);

        $response = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $open->id . '/edit',
            'POST',
            [
                'name' => 'gets a capacity',
                'description' => 'desc',
                'newPlaceName' => 'tent A',
                'start' => '2027-06-05T10:00',
                'end' => '2027-06-05T12:00',
                'capacity' => '3',
                'sectionId' => (string)$section->id,
                'roles' => ['ist'],
            ],
        ));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame(
            [
                str_replace('%count%', '1', $this->translate($app, 'flash.warning.programmeConflicts')),
                $this->translate($app, 'flash.success.programmeSaved'),
            ],
            $this->flashed($app),
        );
        self::assertSame(3, $programmeRepository->getActiveById($open->id, $event)->capacity);
    }

    public function testSavingAProgrammeWithACapacityWithoutOverlapsDoesNotWarn(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'programme-no-overlap-admin@example.com');
        $section = $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'without overlaps');
        $programme = $this->createProgramme($app, 'held alone', $section, 5);
        $this->getService($app, ProgrammeEnrolmentService::class)->adminAssign(
            $programme,
            $this->createPaidIstWithEmail($app, 'single-booked@example.com'),
        );

        $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/edit',
            'POST',
            [
                'name' => 'held alone',
                'description' => 'desc',
                'newPlaceName' => 'tent A',
                'start' => '2027-06-05T10:00',
                'end' => '2027-06-05T12:00',
                'capacity' => '3',
                'sectionId' => (string)$section->id,
                'roles' => ['ist'],
            ],
        ));

        self::assertSame([$this->translate($app, 'flash.success.programmeSaved')], $this->flashed($app));
    }

    public function testAdminSavesAProgrammeWithoutCapacityAsOpen(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'programme-open-admin@example.com');
        $name = 'saved as open ' . bin2hex(random_bytes(4));

        $response = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/new',
            'POST',
            $this->programmeBody($app, $name, '2027-06-05T10:00', '2027-06-05T12:00', ['capacity' => '']),
        ));

        self::assertSame(302, $response->getStatusCode());
        $programme = $this->findByName(
            $this->getService($app, ProgrammeRepository::class),
            $this->getEvent($app),
            $name,
        );
        self::assertNotNull($programme);
        self::assertNull($programme->capacity);

        $form = (string)$app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/edit',
        ))->getBody();
        self::assertMatchesRegularExpression('~name="capacity" min="1"\s+value="">~', $form);
        self::assertStringContainsString(
            htmlspecialchars($this->translate($app, 'programme.admin.formCapacityHelp')),
            $form,
        );
    }

    public function testOpeningAProgrammeWithEnrolmentsWarnsAndKeepsThem(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'programme-opened-admin@example.com');
        $programme = $this->createProgramme($app, 'opened with enrolments', null, 5);
        $this->createNamedEnrolee($app, $programme, 'opened-first-ist@example.com');
        $this->createNamedEnrolee($app, $programme, 'opened-second-ist@example.com');

        $this->saveWithoutCapacity($app, $programme);

        self::assertSame(
            [
                $this->translate($app, 'flash.warning.programmeOpenedWithEnrolments', ['%count%' => '2']),
                $this->translate($app, 'flash.success.programmeSaved'),
            ],
            $this->flashed($app),
        );
        $reloaded = $this->getService($app, ProgrammeRepository::class)
            ->getActiveById($programme->id, $this->getEvent($app));
        self::assertNull($reloaded->capacity);
        self::assertCount(
            2,
            $this->getService($app, ProgrammeEnrolmentRepository::class)->findActiveForProgramme($reloaded),
        );
    }

    public function testOpeningAProgrammeWithoutEnrolmentsDoesNotWarn(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'programme-opened-empty-admin@example.com');
        $programme = $this->createProgramme($app, 'opened without enrolments', null, 5);

        $this->saveWithoutCapacity($app, $programme);

        self::assertSame([$this->translate($app, 'flash.success.programmeSaved')], $this->flashed($app));
    }

    public function testSavingAnOpenProgrammeWithAnAssignedParticipantDoesNotWarn(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'programme-still-open-admin@example.com');
        $programme = $this->createProgramme($app, 'still open', null, null);
        $this->createNamedEnrolee($app, $programme, 'still-open-ist@example.com');

        $this->saveWithoutCapacity($app, $programme);

        self::assertSame([$this->translate($app, 'flash.success.programmeSaved')], $this->flashed($app));
    }

    public function testOverviewShowsAnOpenProgrammeWithoutOccupancy(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'overview-open-admin@example.com');
        $programme = $this->createProgramme($app, 'overview open', null, null);
        $this->createNamedEnrolee($app, $programme, 'open-first-ist@example.com');
        $this->createNamedEnrolee($app, $programme, 'open-second-ist@example.com');

        $overview = (string)$app->handle($this->createRequest('/v2/event/test-event-slug/admin/programmes'))
            ->getBody();
        $detail = (string)$app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id,
        ))->getBody();

        foreach ([$this->extractOverviewCard($overview, $programme), $detail] as $body) {
            self::assertStringContainsString('<b>bez zápisu, zájemci: 2</b>', $body);
            self::assertStringNotContainsString('<b>2/', $body);
            self::assertStringNotContainsString('⚠', $body);
        }
    }

    public function testAutoenrolledProgrammeWithoutCapacityIsNotShownAsOpen(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'overview-autoenrolled-null-admin@example.com');
        $programme = $this->createProgramme($app, 'autoenrolled without capacity', null, null, true);
        $autoenrolled = $this->translate($app, 'programme.admin.autoenrolled');

        $overview = (string)$app->handle($this->createRequest('/v2/event/test-event-slug/admin/programmes'))
            ->getBody();
        $detail = (string)$app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id,
        ))->getBody();

        foreach ([$this->extractOverviewCard($overview, $programme), $detail] as $body) {
            self::assertStringContainsString('<b>' . $autoenrolled . '</b>', $body);
            self::assertStringNotContainsString('bez zápisu', $body);
            self::assertStringNotContainsString('<b>0/', $body);
        }
    }

    public function testFlippingProgrammeToAutoenrolledSoftDeletesActiveEnrolments(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'autoenrolled-toggle-admin@example.com');
        $programme = $this->createProgramme($app, 'toggle to autoenrolled', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'toggle-autoenrolled-ist@example.com');

        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);
        $enrolment = new ProgrammeEnrolment();
        $enrolment->programme = $programme;
        $enrolment->participant = $ist;
        $enrolmentRepository->persist($enrolment);
        self::assertSame(1, $enrolmentRepository->countActiveForProgramme($programme));

        $responseEdit = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/edit',
            'POST',
            [
                'name' => $programme->name,
                'description' => 'desc',
                'newPlaceName' => 'tent A',
                'start' => '2027-06-05T10:00',
                'end' => '2027-06-05T12:00',
                'capacity' => '5',
                'sectionId' => (string)$programme->section->id,
                'isAutoenrolled' => '1',
                'roles' => ['ist'],
            ],
        ));
        self::assertSame(302, $responseEdit->getStatusCode());

        self::assertSame(0, $enrolmentRepository->countActiveForProgramme($programme));

        $eventRepository = $this->getService($app, EventRepository::class);
        $event = $eventRepository->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $programmeRepository = $this->getService($app, ProgrammeRepository::class);
        $reloaded = $programmeRepository->getActiveById($programme->id, $event);
        self::assertTrue($reloaded->isAutoenrolled);
    }

    public function testUnknownRoleValueFailsTheStandardWay(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'tampered-role-admin@example.com');
        $section = $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'tampered');

        $this->expectException(\ValueError::class);
        $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/new',
            'POST',
            [
                'name' => 'tampered role programme',
                'description' => 'desc',
                'newPlaceName' => 'tent A',
                'start' => '2027-06-05T10:00',
                'end' => '2027-06-05T12:00',
                'capacity' => '15',
                'sectionId' => (string)$section->id,
                'roles' => ['ist', 'not-a-role'],
            ],
        ));
    }

    public function testSubcampLimitIsStoredInOptionsOrderAndShownInAdminViews(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'subcamp section');
        $app = $this->loginAdminForEvent($app, $event);
        $basePath = '/v2/event/' . $event->slug . '/admin/programmes';

        $newForm = (string)$app->handle($this->createRequest($basePath . '/new'))->getBody();
        foreach (['orange', 'green', 'purple', 'white'] as $code) {
            self::assertStringContainsString('name="subcamps[]" value="' . $code . '"', $newForm);
        }
        self::assertStringContainsString('Zapsat se mohou jen účastníci z vybraných subcampů.', $newForm);

        $response = $app->handle($this->createRequest($basePath . '/new', 'POST', [
            'name' => 'Služba',
            'description' => 'desc',
            'newPlaceName' => 'tent A',
            'start' => '2027-06-05T10:00',
            'end' => '2027-06-05T12:00',
            'capacity' => '5',
            'sectionId' => (string)$section->id,
            'roles' => ['ist'],
            'subcamps' => ['green', 'orange'],
        ]));
        self::assertSame(302, $response->getStatusCode());

        $programme = $this->findByName($this->getService($app, ProgrammeRepository::class), $event, 'Služba');
        self::assertNotNull($programme);
        self::assertSame(['orange', 'green'], $programme->subcamps);

        $editForm = (string)$app->handle($this->createRequest($basePath . '/' . $programme->id . '/edit'))->getBody();
        self::assertMatchesRegularExpression('/value="orange"\s+checked/', $editForm);
        self::assertMatchesRegularExpression('/value="green"\s+checked/', $editForm);
        self::assertDoesNotMatchRegularExpression('/value="purple"\s+checked/', $editForm);
        self::assertDoesNotMatchRegularExpression('/value="white"\s+checked/', $editForm);

        $list = (string)$app->handle($this->createRequest($basePath))->getBody();
        self::assertStringContainsString('Oranžový, Zelený', $list);

        $detail = (string)$app->handle($this->createRequest($basePath . '/' . $programme->id))->getBody();
        self::assertStringContainsString('Služba (Oranžový, Zelený)', $detail);
    }

    public function testEventWithoutSubcampsRendersNoSubcampCheckboxesAndStoresNoLimit(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'no-subcamp-admin@example.com');

        $form = (string)$app->handle($this->createRequest('/v2/event/test-event-slug/admin/programmes/new'))
            ->getBody();
        self::assertStringNotContainsString('subcamps[]', $form);

        $name = 'no subcamp programme ' . bin2hex(random_bytes(4));
        $response = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/new',
            'POST',
            $this->programmeBody($app, $name, '2027-06-05T10:00', '2027-06-05T12:00'),
        ));
        self::assertSame(302, $response->getStatusCode());

        $programme = $this->findByName(
            $this->getService($app, ProgrammeRepository::class),
            $this->getEvent($app),
            $name,
        );
        self::assertNotNull($programme);
        self::assertSame([], $programme->subcamps);
    }

    public function testPricesRoundTripThroughTheFormAndAreShownInAdminViews(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'priced section');
        $app = $this->loginAdminForEvent($app, $event);
        $basePath = '/v2/event/' . $event->slug . '/admin/programmes';

        $newForm = (string)$app->handle($this->createRequest($basePath . '/new'))->getBody();
        foreach (['pl', 'pp', 'tl', 'tp', 'ist', 'guest', 'ot', 'ttl', 'ttp'] as $role) {
            self::assertStringContainsString('name="prices[' . $role . ']"', $newForm);
        }

        $programme = $this->savePricedProgramme(
            $app,
            $event,
            $section,
            ['pl', 'pp', 'ist'],
            ['pl' => '200', 'pp' => '100', 'ist' => '', 'tl' => '300'],
        );
        self::assertSame(['pl' => 200, 'pp' => 100], $programme->prices);

        $editForm = (string)$app->handle($this->createRequest($basePath . '/' . $programme->id . '/edit'))->getBody();
        self::assertMatchesRegularExpression('~name="prices\[pl\]"[^>]*value="200"~', $editForm);
        self::assertMatchesRegularExpression('~name="prices\[pp\]"[^>]*value="100"~', $editForm);
        self::assertMatchesRegularExpression('~name="prices\[ist\]"[^>]*value=""~', $editForm);

        $expectedPrices = 'Cena: <b>vedoucí patroly 200 Kč, účastník v patrole 100 Kč</b>';
        $overview = (string)$app->handle($this->createRequest($basePath))->getBody();
        self::assertStringContainsString($expectedPrices, $overview);
        $detail = (string)$app->handle($this->createRequest($basePath . '/' . $programme->id))->getBody();
        self::assertStringContainsString($expectedPrices, $detail);
    }

    public function testPostedPricesAreIgnoredWithoutPaidProgrammes(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTypedTestEvent($app, 'default', 'default-posted-prices');
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'free section');
        $app = $this->loginAdminForEvent($app, $event);

        $programme = $this->savePricedProgramme($app, $event, $section, ['ist'], ['ist' => '150']);

        self::assertSame([], $programme->prices);
    }

    /**
     * @param array<string, string> $prices
     * @param array<string, int> $expected
     */
    #[DataProvider('postedPriceProvider')]
    public function testPostedPricesAreNormalised(array $prices, bool $isAutoenrolled, array $expected): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'normalised section');
        $app = $this->loginAdminForEvent($app, $event);

        $programme = $this->savePricedProgramme(
            $app,
            $event,
            $section,
            ['ist', 'guest'],
            $prices,
            $isAutoenrolled ? ['isAutoenrolled' => '1'] : [],
        );

        self::assertSame($expected, $programme->prices);
    }

    /**
     * @return array<string, array{array<string, string>, bool, array<string, int>}>
     */
    public static function postedPriceProvider(): array
    {
        return [
            'price of a ticked role' => [['ist' => '150'], false, ['ist' => 150]],
            'price of an unticked role' => [['ist' => '150', 'pl' => '200'], false, ['ist' => 150]],
            'empty and zero' => [['ist' => '', 'guest' => '0'], false, []],
            'negative and not a number' => [['ist' => '-5', 'guest' => 'abc'], false, []],
            'decimal' => [['ist' => '12.5'], false, []],
            'highest price' => [['ist' => '99999'], false, ['ist' => 99999]],
            'too high' => [['ist' => '100000', 'guest' => '99999999999999999999'], false, [
                'ist' => 99999,
                'guest' => 99999,
            ]],
            'autoenrolled' => [['ist' => '150'], true, []],
        ];
    }

    public function testEventTypeWithoutPaidProgrammesRendersNoPriceInputs(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'no-prices-admin@example.com');
        $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'free section');

        $form = (string)$app->handle($this->createRequest('/v2/event/test-event-slug/admin/programmes/new'))
            ->getBody();

        self::assertStringContainsString('name="roles[]"', $form);
        self::assertStringNotContainsString('prices[', $form);
    }

    public function testUnknownSubcampValueFails(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'tampered subcamp section');
        $app = $this->loginAdminForEvent($app, $event);

        $this->expectException(\LogicException::class);
        $app->handle($this->createRequest('/v2/event/' . $event->slug . '/admin/programmes/new', 'POST', [
            'name' => 'tampered subcamp programme',
            'description' => 'desc',
            'newPlaceName' => 'tent A',
            'start' => '2027-06-05T10:00',
            'end' => '2027-06-05T12:00',
            'capacity' => '5',
            'sectionId' => (string)$section->id,
            'roles' => ['ist'],
            'subcamps' => ['orange', 'not-a-subcamp'],
        ]));
    }

    public function testAdminSetsProgrammeWindow(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'window-admin@example.com');

        $response = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/window',
            'POST',
            [
                'programmeEnrolmentStart' => '2027-05-01T12:00',
                'programmeEnrolmentEnd' => '2027-05-20T12:00',
            ],
        ));
        self::assertSame(302, $response->getStatusCode());

        $eventRepository = $this->getService($app, EventRepository::class);
        $event = $eventRepository->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        self::assertNotNull($event->programmeEnrolmentStart);
        self::assertSame('2027-05-01 12:00', $event->programmeEnrolmentStart->format('Y-m-d H:i'));
    }

    public function testProgrammeTextIsStoredUnescaped(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'raw-text-admin@example.com');

        $uniqueName = 'Kuchyně & "dílna" ' . bin2hex(random_bytes(4));
        $response = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/new',
            'POST',
            $this->programmeBody($app, $uniqueName, '2027-06-05T10:00', '2027-06-05T12:00', [
                'description' => 'a < b',
                'newPlaceName' => "O'Brien",
            ]),
        ));
        self::assertSame(302, $response->getStatusCode());

        $programmeRepository = $this->getService($app, ProgrammeRepository::class);

        $programme = $this->findByName($programmeRepository, $this->getEvent($app), $uniqueName);

        self::assertNotNull($programme);
        self::assertSame($uniqueName, $programme->name);
        self::assertSame('a < b', $programme->description);
        self::assertSame("O'Brien", $programme->getPlaceName());
    }

    public function testProgrammeFormIsNotRenderedWhenEventHasNoSection(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'no-section-form-admin@example.com');
        $sectionsUrl = '/v2/event/test-event-slug/admin/programmes/sections';

        $bodyWithout = (string)$app->handle($this->createRequest('/v2/event/test-event-slug/admin/programmes/new'))
            ->getBody();
        self::assertStringContainsString($this->translate($app, 'programme.admin.formSectionNone'), $bodyWithout);
        self::assertStringContainsString('href="' . $sectionsUrl . '"', $bodyWithout);
        self::assertStringNotContainsString('<form', $bodyWithout);

        $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'first section');
        $bodyWith = (string)$app->handle($this->createRequest('/v2/event/test-event-slug/admin/programmes/new'))
            ->getBody();
        self::assertStringContainsString('id="sectionId"', $bodyWith);
        self::assertStringNotContainsString($this->translate($app, 'programme.admin.formSectionNone'), $bodyWith);
    }

    public function testProgrammeFormRejectsSectionOfAnotherEvent(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'foreign-section-admin@example.com');
        $foreignEvent = $this->getSmallTestEvent($this->getService($app, EventRepository::class));
        $foreignSection = $this->createProgrammeSection($app->getContainer(), $foreignEvent, 'foreign');

        $response = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/new',
            'POST',
            $this->programmeBody($app, 'foreign section', '2027-06-05T10:00', '2027-06-05T12:00', [
                'sectionId' => (string)$foreignSection->id,
            ]),
        ));

        self::assertSame(404, $response->getStatusCode());
    }

    public function testProgrammeEditRejectsSectionOfAnotherEvent(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'foreign-section-edit-admin@example.com');
        $programme = $this->createProgramme($app, 'foreign section edit ' . bin2hex(random_bytes(4)), null, 5);
        $foreignEvent = $this->getSmallTestEvent($this->getService($app, EventRepository::class));
        $foreignSection = $this->createProgrammeSection($app->getContainer(), $foreignEvent, 'foreign');

        $response = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/edit',
            'POST',
            $this->programmeBody($app, $programme->name, '2027-06-05T10:00', '2027-06-05T12:00', [
                'sectionId' => (string)$foreignSection->id,
            ]),
        ));

        self::assertSame(404, $response->getStatusCode());
    }

    public function testProgrammeFormSelectsExistingPlace(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'place-select-admin@example.com');
        $place = $this->getService($app, ProgrammePlaceService::class)
            ->findOrCreateByName($this->getEvent($app), 'Žlutý les');
        $uniqueName = 'with selected place ' . bin2hex(random_bytes(4));

        $response = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/new',
            'POST',
            $this->programmeBody($app, $uniqueName, '2027-06-05T10:00', '2027-06-05T12:00', [
                'placeId' => (string)$place->id,
                'newPlaceName' => '',
            ]),
        ));

        self::assertSame(302, $response->getStatusCode());
        $programme = $this->findByName(
            $this->getService($app, ProgrammeRepository::class),
            $this->getEvent($app),
            $uniqueName,
        );
        self::assertNotNull($programme);
        self::assertSame($place->id, $programme->programmePlace?->id);
        self::assertSame($place->name, $programme->getPlaceName());
    }

    public function testProgrammeFormCreatesNewPlaceInlineAndReusesIt(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'place-inline-admin@example.com');
        $event = $this->getEvent($app);
        $existing = $this->getService($app, ProgrammePlaceService::class)->findOrCreateByName($event, 'other place');
        $names = ['inline place one ' . bin2hex(random_bytes(4)), 'inline place two ' . bin2hex(random_bytes(4))];

        foreach ($names as $name) {
            $app->handle($this->createRequest(
                '/v2/event/test-event-slug/admin/programmes/new',
                'POST',
                $this->programmeBody($app, $name, '2027-06-05T10:00', '2027-06-05T12:00', [
                    'placeId' => (string)$existing->id,
                    'newPlaceName' => ' tent A ',
                ]),
            ));
        }

        $placeRepository = $this->getService($app, ProgrammePlaceRepository::class);
        $tentA = array_values(array_filter(
            $placeRepository->findForEvent($event),
            static fn (ProgrammePlace $place): bool => $place->name === 'tent A',
        ));
        self::assertCount(1, $tentA);
        $programmeRepository = $this->getService($app, ProgrammeRepository::class);
        foreach ($names as $name) {
            $programme = $this->findByName($programmeRepository, $event, $name);
            self::assertNotNull($programme);
            self::assertSame($tentA[0]->id, $programme->programmePlace?->id);
            self::assertSame('tent A', $programme->getPlaceName());
        }
    }

    public function testProgrammeFormWithoutPlaceLeavesItEmpty(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'place-none-admin@example.com');
        $uniqueName = 'without place ' . bin2hex(random_bytes(4));

        $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/new',
            'POST',
            $this->programmeBody($app, $uniqueName, '2027-06-05T10:00', '2027-06-05T12:00', [
                'placeId' => '',
                'newPlaceName' => '   ',
            ]),
        ));

        $programme = $this->findByName(
            $this->getService($app, ProgrammeRepository::class),
            $this->getEvent($app),
            $uniqueName,
        );
        self::assertNotNull($programme);
        self::assertSame('', $programme->getPlaceName());
        self::assertNull($programme->programmePlace);
        self::assertSame(
            [],
            $this->getService($app, ProgrammePlaceRepository::class)->findForEvent($this->getEvent($app)),
        );
    }

    public function testProgrammeFormRejectsPlaceOfAnotherEvent(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'foreign-place-admin@example.com');
        $foreignEvent = $this->getSmallTestEvent($this->getService($app, EventRepository::class));
        $foreignPlace = $this->getService($app, ProgrammePlaceService::class)
            ->findOrCreateByName($foreignEvent, 'foreign place');

        $response = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/new',
            'POST',
            $this->programmeBody($app, 'foreign place', '2027-06-05T10:00', '2027-06-05T12:00', [
                'placeId' => (string)$foreignPlace->id,
                'newPlaceName' => '',
            ]),
        ));

        self::assertSame(404, $response->getStatusCode());
    }

    public function testProgrammeFormRendersPlaceSelect(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'place-select-render-admin@example.com');
        $event = $this->getEvent($app);
        $placeService = $this->getService($app, ProgrammePlaceService::class);
        $assigned = $placeService->findOrCreateByName($event, 'Žlutý les');
        $other = $placeService->findOrCreateByName($event, 'Modrý les');
        $programme = $this->createProgramme($app, 'place select render ' . bin2hex(random_bytes(4)), null, 5);
        $programme->programmePlace = $assigned;
        $this->getService($app, ProgrammeRepository::class)->persist($programme);

        $body = (string)$app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/edit',
        ))->getBody();

        self::assertSame(1, preg_match('~<select[^>]*name="placeId"[^>]*>(.*?)</select>~s', $body, $matches));
        $options = $matches[1];
        self::assertMatchesRegularExpression(
            '~<option value="">\s*' . preg_quote($this->translate($app, 'programme.admin.formPlaceNone'), '~') . '~',
            $options,
        );
        self::assertMatchesRegularExpression('~<option value="' . $assigned->id . '"\s+selected>~', $options);
        self::assertMatchesRegularExpression('~<option value="' . $other->id . '"\s*>~', $options);
        self::assertStringContainsString('Žlutý les', $options);
        self::assertStringContainsString('Modrý les', $options);
        self::assertStringContainsString('name="newPlaceName"', $body);
        self::assertStringNotContainsString('name="place"', $body);
    }

    public function testCreateRejectsEndBeforeStart(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'end-before-start-admin@example.com');

        $uniqueName = 'end before start ' . bin2hex(random_bytes(4));
        $response = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/new',
            'POST',
            $this->programmeBody($app, $uniqueName, '2027-06-05T12:00', '2027-06-05T10:00'),
        ));

        self::assertSame(302, $response->getStatusCode());
        $programmeRepository = $this->getService($app, ProgrammeRepository::class);
        self::assertNull($this->findByName($programmeRepository, $this->getEvent($app), $uniqueName));
    }

    public function testCreateRejectsUnparsableStart(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'unparsable-start-admin@example.com');

        $uniqueName = 'unparsable start ' . bin2hex(random_bytes(4));
        $response = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/new',
            'POST',
            $this->programmeBody($app, $uniqueName, 'abc', '2027-06-05T10:00'),
        ));

        self::assertSame(302, $response->getStatusCode());
        $programmeRepository = $this->getService($app, ProgrammeRepository::class);
        self::assertNull($this->findByName($programmeRepository, $this->getEvent($app), $uniqueName));
    }

    public function testCreateRejectsOverflowingDate(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'overflowing-date-admin@example.com');

        $uniqueName = 'overflowing date ' . bin2hex(random_bytes(4));
        $response = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/new',
            'POST',
            $this->programmeBody($app, $uniqueName, '2027-02-30T10:00', '2027-03-05T10:00'),
        ));

        self::assertSame(302, $response->getStatusCode());
        $programmeRepository = $this->getService($app, ProgrammeRepository::class);
        self::assertNull($this->findByName($programmeRepository, $this->getEvent($app), $uniqueName));
    }

    public function testUpdateRejectsEndEqualToStart(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'end-equals-start-admin@example.com');
        $programme = $this->createProgramme($app, 'end equals start ' . bin2hex(random_bytes(4)), null, 5);
        $startBefore = $programme->start->format('Y-m-d H:i');
        $endBefore = $programme->end->format('Y-m-d H:i');

        $response = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/edit',
            'POST',
            $this->programmeBody($app, $programme->name, '2027-06-05T15:00', '2027-06-05T15:00'),
        ));

        self::assertSame(302, $response->getStatusCode());
        $programmeRepository = $this->getService($app, ProgrammeRepository::class);
        $reloaded = $programmeRepository->getActiveById($programme->id, $this->getEvent($app));
        self::assertSame($startBefore, $reloaded->start->format('Y-m-d H:i'));
        self::assertSame($endBefore, $reloaded->end->format('Y-m-d H:i'));
    }

    public function testWindowRejectsEndBeforeStart(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'window-end-before-start-admin@example.com');
        $before = $this->getEvent($app)->programmeEnrolmentStart?->format('Y-m-d H:i');
        $endBefore = $this->getEvent($app)->programmeEnrolmentEnd?->format('Y-m-d H:i');

        $response = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/window',
            'POST',
            ['programmeEnrolmentStart' => '2027-05-20T12:00', 'programmeEnrolmentEnd' => '2027-05-01T12:00'],
        ));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame($before, $this->getEvent($app)->programmeEnrolmentStart?->format('Y-m-d H:i'));
        self::assertSame($endBefore, $this->getEvent($app)->programmeEnrolmentEnd?->format('Y-m-d H:i'));
    }

    public function testWindowRejectsUnparsableValue(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'window-garbage-admin@example.com');
        $before = $this->getEvent($app)->programmeEnrolmentStart?->format('Y-m-d H:i');
        $endBefore = $this->getEvent($app)->programmeEnrolmentEnd?->format('Y-m-d H:i');

        $response = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/window',
            'POST',
            ['programmeEnrolmentStart' => 'garbage', 'programmeEnrolmentEnd' => ''],
        ));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame($before, $this->getEvent($app)->programmeEnrolmentStart?->format('Y-m-d H:i'));
        self::assertSame($endBefore, $this->getEvent($app)->programmeEnrolmentEnd?->format('Y-m-d H:i'));
    }

    public function testWindowAllowsOneSideOnly(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'window-one-side-admin@example.com');

        $response = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/window',
            'POST',
            ['programmeEnrolmentStart' => '2027-05-01T12:00', 'programmeEnrolmentEnd' => ''],
        ));

        self::assertSame(302, $response->getStatusCode());
        $event = $this->getEvent($app);
        self::assertSame('2027-05-01 12:00', $event->programmeEnrolmentStart?->format('Y-m-d H:i'));
        self::assertNull($event->programmeEnrolmentEnd);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function getEvent(App $app): Event
    {
        return $this->getService($app, EventRepository::class)->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
    }

    /**
     * @param App<ContainerInterface> $app
     * @param array<string, list<string>|string> $overrides
     * @return array<string, list<string>|string>
     */
    private function programmeBody(App $app, string $name, string $start, string $end, array $overrides = []): array
    {
        $section = $this->createProgrammeSection($app->getContainer(), $this->getEvent($app));

        return array_merge([
            'name' => $name,
            'description' => 'desc',
            'newPlaceName' => 'tent A',
            'start' => $start,
            'end' => $end,
            'capacity' => '5',
            'sectionId' => (string)$section->id,
            'roles' => ['ist'],
        ], $overrides);
    }

    public function testAdminAssignsAndRemovesParticipant(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'assign-admin@example.com');
        $programme = $this->createProgramme($app, 'assignable', null, 1);
        $ist = $this->createPaidIstWithEmail($app, 'assignee@example.com');

        $assigned = $this->requestFollowingRedirects($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/assign',
            'POST',
            ['participantId' => (string)$ist->id],
        ));
        $this->assertEndsOnDetail($app, $assigned, $programme, 'success', 'flash.success.programmeParticipantAssigned');

        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);
        self::assertSame(1, $enrolmentRepository->countActiveForProgramme($programme));

        $removed = $this->requestFollowingRedirects($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/remove/' . $ist->id,
            'POST',
        ));
        $this->assertEndsOnDetail($app, $removed, $programme, 'success', 'flash.success.programmeParticipantRemoved');
        self::assertSame(0, $enrolmentRepository->countActiveForProgramme($programme));
    }

    public function testAdminAssignFlagsSubcampMismatchAsIrregular(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'irregular-subcamp-admin@example.com');
        $programme = $this->createProgramme($app, 'orange workshop', null, 5);
        $programme->roles = [ParticipantRole::TroopLeader];
        $programme->subcamps = ['orange'];
        $this->getService($app, ProgrammeRepository::class)->persist($programme);
        $leader = $this->createParticipantWithRole(
            $app->getContainer(),
            'tl',
            $this->getService($app, EventRepository::class)->getOneBy(['slug' => self::TEST_EVENT_SLUG]),
        );
        $leader->subcamp = 'green';
        $this->getService($app, ParticipantRepository::class)->persist($leader);
        $leaderUser = $this->getService($app, UserRepository::class)->get($leader->getUserButNotNull()->id);
        $leaderUser->status = UserStatus::Paid;
        $this->getService($app, UserRepository::class)->persist($leaderUser);

        $assign = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/assign',
            'POST',
            ['participantId' => (string)$leader->id],
        ));
        self::assertSame(302, $assign->getStatusCode());
        self::assertSame(
            1,
            $this->getService($app, ProgrammeEnrolmentRepository::class)->countActiveForProgramme($programme),
        );

        $body = (string)$app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id,
        ))->getBody();
        self::assertStringContainsString('⚠ mimo pravidla', $body);
    }

    public function testAdminAssignFlagsTroopMemberOfOtherSubcampLeaderAsIrregular(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'irregular-member-admin@example.com');
        $programme = $this->createProgramme($app, 'orange member workshop', null, 5);
        $programme->roles = [ParticipantRole::TroopParticipant];
        $programme->subcamps = ['orange'];
        $this->getService($app, ProgrammeRepository::class)->persist($programme);
        $event = $this->getService($app, EventRepository::class)->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $leader = $this->createParticipantWithRole($app->getContainer(), 'tl', $event);
        $leader->subcamp = 'green';
        $this->getService($app, ParticipantRepository::class)->persist($leader);
        $member = $this->createParticipantWithRole($app->getContainer(), 'tp', $event);
        $this->tieToTroop($app, $member, $leader);
        $userRepository = $this->getService($app, UserRepository::class);
        $memberUser = $userRepository->get($member->getUserButNotNull()->id);
        $memberUser->status = UserStatus::Paid;
        $userRepository->persist($memberUser);

        $assign = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/assign',
            'POST',
            ['participantId' => (string)$member->id],
        ));
        self::assertSame(302, $assign->getStatusCode());

        $body = (string)$app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id,
        ))->getBody();
        self::assertStringContainsString('⚠ mimo pravidla', $body);
    }

    public function testSubcampChangeKeepsEnrolments(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'keep section');
        $programme = new Programme();
        $programme->name = 'orange keep';
        $programme->description = 'description';
        $programme->start = DateTimeUtils::getDateTime('2027-06-05 10:00');
        $programme->end = DateTimeUtils::getDateTime('2027-06-05 12:00');
        $programme->capacity = 5;
        $programme->isAutoenrolled = false;
        $programme->event = $event;
        $programme->section = $section;
        $programme->roles = [ParticipantRole::TroopLeader];
        $programme->subcamps = ['orange'];
        $this->getService($app, ProgrammeRepository::class)->persist($programme);
        $leader = $this->createParticipantWithRole($app->getContainer(), 'tl', $event);
        $leader->subcamp = 'orange';
        $this->getService($app, ParticipantRepository::class)->persist($leader);
        $this->getService($app, ProgrammeEnrolmentRepository::class)->create($programme, $leader);

        $app = $this->loginAdminForEvent($app, $event);
        $changeResponse = $app->handle($this->createRequest(
            '/v2/event/' . $event->slug . '/admin/' . $leader->id . '/changeDetails',
            'POST',
            ['firstName' => 'Tina', 'subcamp' => 'green'],
        ));

        self::assertSame(302, $changeResponse->getStatusCode());

        self::assertSame('green', $this->getFreshParticipant($app, $leader)->subcamp);
        self::assertSame(
            1,
            $this->getService($app, ProgrammeEnrolmentRepository::class)->countActiveForProgramme($programme),
        );
    }

    public function testAssignToAutoenrolledProgrammeIsGracefullyRejected(): void
    {
        $app = $this->getTestApp();
        $app = $this->loginAdminForEvent($app, $this->getEvent($app));
        $programme = $this->createProgramme($app, 'ceremony', null, 999, true);
        $ist = $this->createPaidIstWithEmail($app, 'autoenrolled-assignee@example.com');

        $followed = $this->requestFollowingRedirects($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/assign',
            'POST',
            ['participantId' => (string)$ist->id],
        ));

        $this->assertRefusedTo(
            $app,
            $followed,
            $this->getEvent($app),
            'admin-dashboard',
            'warning',
            'flash.warning.programmeAutoenrolledNoAssign',
        );

        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);
        self::assertSame(0, $enrolmentRepository->countActiveForProgramme($programme));
    }

    public function testAssignCancelledParticipantIsGracefullyRejected(): void
    {
        $app = $this->getTestApp();
        $app = $this->loginAdminForEvent($app, $this->getEvent($app));
        $programme = $this->createProgramme($app, 'cancelled-assign workshop', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'cancelled-assignee@example.com');
        $userRepository = $this->getService($app, UserRepository::class);
        $user = $ist->getUserButNotNull();
        $user->status = UserStatus::Cancelled;
        $userRepository->persist($user);

        $followed = $this->requestFollowingRedirects($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/assign',
            'POST',
            ['participantId' => (string)$ist->id],
        ));

        $this->assertRefusedTo(
            $app,
            $followed,
            $this->getEvent($app),
            'admin-dashboard',
            'warning',
            'flash.warning.programmeCancelledNoAssign',
        );
        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);
        self::assertSame(0, $enrolmentRepository->countActiveForProgramme($programme));
    }

    public function testAssignAlreadyAssignedParticipantIsRefused(): void
    {
        $app = $this->getTestApp();
        $app = $this->loginAdminForEvent($app, $this->getEvent($app));
        $programme = $this->createProgramme($app, 'already assigned workshop', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'already-assigned-assignee@example.com');
        $this->getService($app, ProgrammeEnrolmentService::class)->adminAssign($programme, $ist);

        $followed = $this->requestFollowingRedirects($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/assign',
            'POST',
            ['participantId' => (string)$ist->id],
        ));

        $this->assertRefusedTo(
            $app,
            $followed,
            $this->getEvent($app),
            'admin-dashboard',
            'warning',
            'flash.warning.programmeAlreadyAssigned',
        );
        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);
        self::assertSame(1, $enrolmentRepository->countActiveForProgramme($programme));
    }

    public function testProgrammeAdminRefusedAssignEndsOnProgrammes(): void
    {
        $app = $this->getTestApp();
        $app = $this->loginAdminForEvent($app, $this->getEvent($app), UserRole::ProgrammeAdmin);
        $programme = $this->createProgramme($app, 'programme admin refused workshop', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'programme-admin-refused-assignee@example.com');
        $this->getService($app, ProgrammeEnrolmentService::class)->adminAssign($programme, $ist);

        $followed = $this->requestFollowingRedirects($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/assign',
            'POST',
            ['participantId' => (string)$ist->id],
        ));

        $this->assertRefusedTo(
            $app,
            $followed,
            $this->getEvent($app),
            'admin-programmes',
            'warning',
            'flash.warning.programmeAlreadyAssigned',
        );
        self::assertSame(
            [['type' => 'warning', 'message' => $this->translate($app, 'flash.warning.programmeAlreadyAssigned')]],
            $followed->shownMessages,
        );
    }

    public function testRemoveNotAssignedParticipantIsRefused(): void
    {
        $app = $this->getTestApp();
        $app = $this->loginAdminForEvent($app, $this->getEvent($app));
        $programme = $this->createProgramme($app, 'not assigned workshop', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'not-assigned-removee@example.com');

        $followed = $this->requestFollowingRedirects($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/remove/' . $ist->id,
            'POST',
        ));

        $this->assertRefusedTo(
            $app,
            $followed,
            $this->getEvent($app),
            'admin-dashboard',
            'warning',
            'flash.warning.programmeNotAssigned',
        );
        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);
        self::assertSame(0, $enrolmentRepository->countActiveForProgramme($programme));
    }

    public function testAssignUnknownParticipantIdIsGracefullyRejected(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'unknown-id-assign-admin@example.com');
        $programme = $this->createProgramme($app, 'unknown id workshop', null, 5);

        $followed = $this->requestFollowingRedirects($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/assign',
            'POST',
            ['participantId' => '999999'],
        ));

        $this->assertEndsOnDetail($app, $followed, $programme, 'warning', 'flash.warning.programmeParticipantNotFound');

        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);
        self::assertSame(0, $enrolmentRepository->countActiveForProgramme($programme));
    }

    public function testAssignParticipantOfOtherEventIsRejected(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'other-event-assign-admin@example.com');
        $programme = $this->createProgramme($app, 'other event workshop', null, 5);
        $otherEvent = $this->getSmallTestEvent($this->getService($app, EventRepository::class));
        $foreigner = $this->createParticipantWithRole($app->getContainer(), 'ist', $otherEvent);

        $followed = $this->requestFollowingRedirects($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/assign',
            'POST',
            ['participantId' => (string)$foreigner->id],
        ));

        $this->assertEndsOnDetail($app, $followed, $programme, 'warning', 'flash.warning.programmeParticipantNotFound');

        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);
        self::assertSame(0, $enrolmentRepository->countActiveForProgramme($programme));
    }

    public function testDetailRendersParticipantIdInputInsteadOfSelect(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'id-input-admin@example.com');
        $programme = $this->createProgramme($app, 'id input workshop', null, 5);

        $response = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id,
        ));
        $body = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('type="number"', $body);
        self::assertStringContainsString('name="participantId"', $body);
        self::assertStringNotContainsString('<select', $body);
    }

    public function testProgrammeExportOmitsEmailForProgrammeAdmin(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'export-scoped-admin@example.com', UserRole::ProgrammeAdmin);
        $programme = $this->createProgramme($app, 'export scoped workshop', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'export-scoped-ist@example.com');
        $this->getService($app, ProgrammeEnrolmentService::class)->adminAssign($programme, $ist);

        $response = $app->handle($this->createRequest('/v2/event/test-event-slug/admin/export/programmes'));
        $body = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('export scoped workshop', $body);
        self::assertStringNotContainsString(',email,', $body);
        self::assertStringNotContainsString('export-scoped-ist@example.com', $body);
    }

    public function testProgrammeExportRoutesAreServedToAdmin(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'export-routes-admin@example.com');
        $programme = $this->createProgramme($app, 'export route workshop', null, 5);
        $ist = $this->createPaidIstWithEmail($app, 'export-route-ist@example.com');
        $this->getService($app, ProgrammeEnrolmentService::class)->adminAssign($programme, $ist);

        $csvResponse = $app->handle($this->createRequest('/v2/event/test-event-slug/admin/export/programmes'));
        $csvBody = (string)$csvResponse->getBody();
        self::assertSame(200, $csvResponse->getStatusCode());
        self::assertStringContainsString('text/csv', $csvResponse->getHeaderLine('Content-Type'));
        self::assertStringContainsString('export route workshop', $csvBody);
        self::assertStringContainsString('export-route-ist@example.com', $csvBody);

        $printAllResponse = $app->handle(
            $this->createRequest('/v2/event/test-event-slug/admin/export/programmes-print'),
        );
        self::assertSame(200, $printAllResponse->getStatusCode());
        self::assertStringContainsString('application/pdf', $printAllResponse->getHeaderLine('Content-Type'));

        $printOneResponse = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/print',
        ));
        self::assertSame(200, $printOneResponse->getStatusCode());
        self::assertStringContainsString('application/pdf', $printOneResponse->getHeaderLine('Content-Type'));
    }

    public function testAdminImageRouteServesImageWhileWindowIsClosed(): void
    {
        $app = $this->getTestApp();
        $this->closeProgrammeWindow($app);
        $app = $this->createLoggedAdmin($app, 'image-route-admin@example.com');
        $programmeWithImage = $this->createProgramme($app, 'admin image workshop', null, 5);
        $uploadPath = $this->attachImage($app, $programmeWithImage);
        $programmeWithoutImage = $this->createProgramme($app, 'admin imageless workshop', null, 5);

        try {
            $response = $app->handle($this->createRequest(
                '/v2/event/test-event-slug/admin/programmes/' . $programmeWithImage->id . '/image',
            ));
            self::assertSame(200, $response->getStatusCode());
            self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
            self::assertStringStartsWith("\x89PNG", (string)$response->getBody());

            $responseWithoutImage = $app->handle($this->createRequest(
                '/v2/event/test-event-slug/admin/programmes/' . $programmeWithoutImage->id . '/image',
            ));
            self::assertSame(404, $responseWithoutImage->getStatusCode());
        } finally {
            @unlink($uploadPath);
        }
    }

    public function testOverviewShowsProgrammesAsCardsGroupedByDay(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'overview-cards-admin@example.com');
        $programmeWithImage = $this->createProgramme($app, 'overview card with image', null, 5);
        $uploadPath = $this->attachImage($app, $programmeWithImage);
        $programmeNextDay = $this->createProgramme($app, 'overview card next day', null, 5);
        $programmeNextDay->start = DateTimeUtils::getDateTime('2027-06-06 09:00');
        $programmeNextDay->end = DateTimeUtils::getDateTime('2027-06-06 11:00');
        $this->getService($app, ProgrammeRepository::class)->persist($programmeNextDay);

        try {
            $response = $app->handle($this->createRequest('/v2/event/test-event-slug/admin/programmes'));
        } finally {
            @unlink($uploadPath);
        }
        $body = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringNotContainsString('<table', $body);
        self::assertStringContainsString('href="/v2/event/test-event-slug/admin/dashboard"', $body);
        self::assertStringContainsString('<h2>5. 6. 2027</h2>', $body);
        self::assertStringContainsString('<h2>6. 6. 2027</h2>', $body);

        $eventRepository = $this->getService($app, EventRepository::class);
        $event = $eventRepository->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $programmes = $this->getService($app, ProgrammeRepository::class)->findActiveForEvent($event);
        $days = [];
        foreach ($programmes as $programme) {
            $days[$programme->start->format('Y-m-d')] = true;
            self::assertStringContainsString(
                '<h3><a href="/v2/event/test-event-slug/admin/programmes/' . $programme->id . '">',
                $body,
            );
        }
        self::assertSame(1 + count($days) + count($programmes), substr_count($body, 'class="card"'));

        $image = $this->getService($app, ProgrammeImageRepository::class)->findFirstForProgramme($programmeWithImage);
        self::assertNotNull($image);
        self::assertStringContainsString(
            'src="/v2/event/test-event-slug/admin/programmes/' . $programmeWithImage->id . '/images/' . $image->id
            . '/thumb"',
            $body,
        );
        self::assertStringNotContainsString(
            '/v2/event/test-event-slug/admin/programmes/' . $programmeNextDay->id . '/image',
            $body,
        );
    }

    public function testDetailShowsEnroleesInCardWithMendLinkForAdmin(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'detail-card-admin@example.com');
        $programme = $this->createProgramme($app, 'detail card workshop', null, 5);
        $ist = $this->createNamedEnrolee($app, $programme, 'detail-card-ist@example.com');
        $uploadPath = $this->attachImage($app, $programme);

        try {
            $response = $app->handle($this->createRequest(
                '/v2/event/test-event-slug/admin/programmes/' . $programme->id,
            ));
        } finally {
            @unlink($uploadPath);
        }
        $body = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringNotContainsString('<table', $body);
        self::assertStringContainsString(
            '<a href="/v2/event/test-event-slug/admin/' . $ist->id . '/mend">Detailo Enrolee</a>',
            $body,
        );
        self::assertStringContainsString(
            'action="/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/remove/' . $ist->id . '"',
            $body,
        );
        self::assertStringContainsString(
            'action="/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/assign"',
            $body,
        );
        self::assertStringContainsString(
            'src="/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/image"',
            $body,
        );
    }

    public function testDetailShowsWhoHasPaid(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->initializeMailerSettings($app, $event);
        $programme = $this->createPaidProgramme($app, $event);
        $enrolmentService = $this->getService($app, ProgrammeEnrolmentService::class);
        $paid = $this->createPaidIstOnEvent($app, $event, 'paid');
        $enrolmentService->adminAssign($programme, $paid);
        $this->payNewestOrder($app, $event);
        $waived = $this->createPaidIstOnEvent($app, $event, 'waived');
        $enrolmentService->adminAssign($programme, $waived);
        $this->getService($app, ParticipantService::class)
            ->cancelPayment($this->ordersOf($app, $event)[0]->payment, 'reason');
        $paidMember = $this->createPatrolMemberOnEvent($app, $event, 'paid');
        $enrolmentService->adminAssign($programme, $paidMember);
        $this->payNewestOrder($app, $event);
        $waitingMember = $this->createPatrolMemberOnEvent($app, $event, 'waiting');
        $enrolmentService->adminAssign($programme, $waitingMember);
        $free = $this->createParticipantWithStatus($app, 'guest', $event, UserStatus::Paid);
        $enrolmentService->adminAssign($programme, $free);

        $body = $this->fetchDetailAsAdmin($app, $event, $programme);

        $labels = ['zaplaceno', 'čeká na platbu', 'bez platby'];
        self::assertSame(['zaplaceno'], $this->findInRow($body, $paid, $labels));
        self::assertSame(['zaplaceno'], $this->findInRow($body, $paidMember, $labels));
        self::assertSame(['bez platby'], $this->findInRow($body, $waived, $labels));
        self::assertSame(['čeká na platbu'], $this->findInRow($body, $waitingMember, $labels));
        self::assertSame([], $this->findInRow($body, $free, $labels));

        $confirm = 'data-confirm="Účastník má program zaplacený. Po odebrání je potřeba peníze vrátit. Odebrat?"';
        self::assertSame([$confirm], $this->findInRow($body, $paid, [$confirm]));
        self::assertSame([$confirm], $this->findInRow($body, $paidMember, [$confirm]));
        self::assertSame(2, substr_count($body, 'data-confirm'));
        self::assertStringContainsString('/js/confirm-submit.js', $body);
    }

    public function testDetailWithoutPaidProgrammesHasNoPaymentLabels(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTypedTestEvent($app, 'default', 'default-without-orders');
        $programme = $this->createPaidProgramme($app, $event);
        $ist = $this->createPaidIstOnEvent($app, $event, 'enrolled');
        $this->getService($app, ProgrammeEnrolmentService::class)->adminAssign($programme, $ist);

        $body = $this->fetchDetailAsAdmin($app, $event, $programme);

        self::assertSame([], $this->findInRow($body, $ist, ['zaplaceno', 'čeká na platbu', 'bez platby']));
        self::assertStringNotContainsString('data-confirm', $body);
        self::assertStringNotContainsString('/js/confirm-submit.js', $body);
    }

    public function testDetailQueryCountDoesNotGrowWithOrders(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->initializeMailerSettings($app, $event);
        $programme = $this->createPaidProgramme($app, $event);

        $this->assignPayingIsts($app, $event, $programme, 2);
        $queriesWithTwoOrders = $this->countDetailQueries($app, $event, $programme);
        $this->assignPayingIsts($app, $event, $programme, 3);
        $queriesWithFiveOrders = $this->countDetailQueries($app, $event, $programme);

        self::assertSame(5, substr_count($this->fetchDetailAsAdmin($app, $event, $programme), 'čeká na platbu'));
        self::assertSame($queriesWithTwoOrders, $queriesWithFiveOrders);
    }

    public function testDeleteConfirmationCountsThePaidOrders(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->initializeMailerSettings($app, $event);
        $withPaid = $this->createPaidProgramme($app, $event);
        $this->assignPayingIsts($app, $event, $withPaid, 1);
        $this->payNewestOrder($app, $event);
        $this->assignPayingIsts($app, $event, $withPaid, 1);
        $this->payNewestOrder($app, $event);
        $this->assignPayingIsts($app, $event, $withPaid, 1);
        $withWaiting = $this->createPaidProgramme($app, $event);
        $this->assignPayingIsts($app, $event, $withWaiting, 1);

        $body = $this->fetchAsAdmin($app, $event, 'admin-programmes');

        self::assertStringContainsString(
            'smažou: 3. Počet zaplacených objednávek, za které bude potřeba vrátit peníze: 2."',
            $this->extractOverviewCard($body, $withPaid),
        );
        self::assertStringNotContainsString('zaplacených', $this->extractOverviewCard($body, $withWaiting));
    }

    public function testEditFormAsksBeforePaidOrdersAreCancelledByAutoenrolment(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->initializeMailerSettings($app, $event);
        $withPaid = $this->createPaidProgramme($app, $event);
        $this->assignPayingIsts($app, $event, $withPaid, 1);
        $this->payNewestOrder($app, $event);
        $withWaiting = $this->createPaidProgramme($app, $event);
        $this->assignPayingIsts($app, $event, $withWaiting, 1);

        $body = $this->fetchAsAdmin($app, $event, 'admin-programme-edit', [
            'programmeId' => (string)$withPaid->id,
        ]);
        $bodyWithoutPaid = $this->fetchAsAdmin($app, $event, 'admin-programme-edit', [
            'programmeId' => (string)$withWaiting->id,
        ]);

        self::assertMatchesRegularExpression(
            '~<input id="isAutoenrolled"[^>]*data-confirm="[^"]*zaplacených objednávek[^"]*: 1\."~u',
            $body,
        );
        self::assertStringContainsString('/js/confirm-submit.js', $body);
        self::assertStringNotContainsString('data-confirm', $bodyWithoutPaid);
        self::assertStringNotContainsString('/js/confirm-submit.js', $bodyWithoutPaid);
    }

    public function testOverviewCountsPaidOrdersInOneQuery(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->initializeMailerSettings($app, $event);
        $this->assignPayingIsts($app, $event, $this->createPaidProgramme($app, $event), 1);
        $this->payNewestOrder($app, $event);
        $queriesWithOneProgramme = $this->findOverviewQueriesAboutOrders($app, $event);

        for ($i = 0; $i < 3; $i++) {
            $this->assignPayingIsts($app, $event, $this->createPaidProgramme($app, $event), 1);
            $this->payNewestOrder($app, $event);
        }

        self::assertCount(1, $queriesWithOneProgramme);
        self::assertCount(1, $this->findOverviewQueriesAboutOrders($app, $event));
    }

    public function testOverviewWithoutPaidProgrammesDoesNotCountOrders(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTypedTestEvent($app, 'default', 'default-overview-orders');
        $this->createPaidProgramme($app, $event);

        self::assertSame([], $this->findOverviewQueriesAboutOrders($app, $event));
    }

    public function testEditFormRendersAsCardWithCurrentImage(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'edit-card-admin@example.com');
        $programme = $this->createProgramme($app, 'edit card workshop', null, 5);
        $uploadPath = $this->attachImage($app, $programme);

        try {
            $response = $app->handle($this->createRequest(
                '/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/edit',
            ));
        } finally {
            @unlink($uploadPath);
        }
        $body = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('card text-left', $body);
        self::assertStringContainsString('class="programme-thumbnail"', $body);
        $image = $this->getService($app, ProgrammeImageRepository::class)->findFirstForProgramme($programme);
        self::assertNotNull($image);
        self::assertStringContainsString(
            'src="/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/images/' . $image->id . '/thumb"',
            $body,
        );
        self::assertStringContainsString('form-control form-wide', $body);
        self::assertStringContainsString('class="btn btn-small" type="submit"', $body);
        self::assertStringContainsString('btn btn-small btn-grey', $body);
        self::assertStringContainsString('name="images[]"', $body);
    }

    public function testNewFormRendersWithoutThumbnail(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'new-card-admin@example.com');
        $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'new card section');

        $response = $app->handle($this->createRequest('/v2/event/test-event-slug/admin/programmes/new'));
        $body = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('card text-left', $body);
        self::assertStringContainsString('form-control form-wide', $body);
        self::assertStringNotContainsString('programme-thumbnail', $body);
    }

    public function testDetailHidesMendLinkFromProgrammeAdmin(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'detail-card-programme-admin@example.com', UserRole::ProgrammeAdmin);
        $programme = $this->createProgramme($app, 'detail card scoped workshop', null, 5);
        $ist = $this->createNamedEnrolee($app, $programme, 'detail-card-scoped-ist@example.com');

        $response = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id,
        ));
        $body = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Detailo Enrolee', $body);
        self::assertStringNotContainsString('/admin/' . $ist->id . '/mend', $body);
        self::assertStringContainsString(
            'action="/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/remove/' . $ist->id . '"',
            $body,
        );
    }

    public function testOverviewHidesDashboardLinkFromProgrammeAdmin(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'overview-programme-admin@example.com', UserRole::ProgrammeAdmin);

        $response = $app->handle($this->createRequest('/v2/event/test-event-slug/admin/programmes'));
        $body = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringNotContainsString('href="/v2/event/test-event-slug/admin/dashboard"', $body);
    }

    public function testDetailOfAutoenrolledProgrammeShowsNoteInsteadOfAssignForm(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'detail-card-autoenrolled-admin@example.com');
        $programme = $this->createProgramme($app, 'detail card ceremony', null, 999, true);

        $response = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id,
        ));
        $body = (string)$response->getBody();
        $note = $this->getService($app, TranslatorInterface::class)->trans('programme.admin.autoenrolledNote');

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString($note, $body);
        self::assertStringNotContainsString('/programmes/' . $programme->id . '/assign', $body);
    }

    public function testOverviewMarksOnlyOverCapacityProgramme(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'overview-capacity-admin@example.com');
        $overCapacity = $this->createProgramme($app, 'overview over capacity', null, 1);
        $withinCapacity = $this->createProgramme($app, 'overview within capacity', null, 5);
        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);
        $emails = [
            'capacity-first-ist@example.com' => $overCapacity,
            'capacity-second-ist@example.com' => $overCapacity,
            'capacity-third-ist@example.com' => $withinCapacity,
        ];
        foreach ($emails as $email => $programme) {
            $enrolment = new ProgrammeEnrolment();
            $enrolment->programme = $programme;
            $enrolment->participant = $this->createPaidIstWithEmail($app, $email);
            $enrolmentRepository->persist($enrolment);
        }

        $response = $app->handle($this->createRequest('/v2/event/test-event-slug/admin/programmes'));
        $body = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('2/1 ⚠', $this->extractOverviewCard($body, $overCapacity));
        self::assertStringNotContainsString('⚠', $this->extractOverviewCard($body, $withinCapacity));
        self::assertStringContainsString('1/5', $this->extractOverviewCard($body, $withinCapacity));
    }

    public function testOverviewDeleteFormAsksForConfirmationWithEnrolmentCount(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'overview-confirm-admin@example.com');
        $withEnrolments = $this->createProgramme($app, 'overview confirm with enrolments', null, 5);
        $withoutEnrolments = $this->createProgramme($app, 'overview confirm without enrolments', null, 5);
        $this->createNamedEnrolee($app, $withEnrolments, 'confirm-first-ist@example.com');
        $this->createNamedEnrolee($app, $withEnrolments, 'confirm-second-ist@example.com');

        $response = $app->handle($this->createRequest('/v2/event/test-event-slug/admin/programmes'));
        $body = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode());
        $translator = $this->getService($app, TranslatorInterface::class);
        $cardWithEnrolments = $this->extractOverviewCard($body, $withEnrolments);
        $cardWithoutEnrolments = $this->extractOverviewCard($body, $withoutEnrolments);
        $confirmText = fn (int $count): string => htmlspecialchars(
            $translator->trans('programme.admin.deleteConfirm', ['%count%' => $count]),
        );
        self::assertStringContainsString('data-confirm="' . $confirmText(2) . '"', $cardWithEnrolments);
        self::assertStringContainsString('data-confirm="' . $confirmText(0) . '"', $cardWithoutEnrolments);
        self::assertStringNotContainsString('onsubmit=', $cardWithEnrolments);
        self::assertStringContainsString('js/confirm-submit.js', $body);
    }

    public function testOverviewCardShowsTranslatedTargetRoles(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'overview-roles-admin@example.com');
        $programme = $this->createProgramme($app, 'overview roles workshop', null, 5);
        $programme->roles = [ParticipantRole::Ist, ParticipantRole::TroopLeader];
        $this->getService($app, ProgrammeRepository::class)->persist($programme);

        $response = $app->handle($this->createRequest('/v2/event/test-event-slug/admin/programmes'));
        $card = $this->extractOverviewCard((string)$response->getBody(), $programme);
        $translator = $this->getService($app, TranslatorInterface::class);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString(htmlspecialchars($translator->trans('role.ist')), $card);
        self::assertStringContainsString(htmlspecialchars($translator->trans('role.tl')), $card);
        self::assertStringNotContainsString('role.', $card);
    }

    public function testProgrammeAdminReachesAdminImageRoute(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'image-route-programme-admin@example.com', UserRole::ProgrammeAdmin);
        $programme = $this->createProgramme($app, 'programme admin image workshop', null, 5);
        $uploadPath = $this->attachImage($app, $programme);

        try {
            $response = $app->handle($this->createRequest(
                '/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/image',
            ));
        } finally {
            @unlink($uploadPath);
        }

        self::assertSame(200, $response->getStatusCode());
    }

    public function testAdminImageServesProgrammeOfAnyRole(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'image-any-role-programme-admin@example.com', UserRole::ProgrammeAdmin);
        $programme = $this->createProgramme($app, 'patrol leaders image workshop', null, 5);
        $programme->roles = [ParticipantRole::PatrolLeader];
        $uploadPath = $this->attachImage($app, $programme);

        try {
            $response = $app->handle($this->createRequest(
                '/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/image',
            ));
        } finally {
            @unlink($uploadPath);
        }

        self::assertSame(200, $response->getStatusCode());
    }

    public function testNonProgrammeAdminIsDenied(): void
    {
        $app = $this->getTestApp();
        $user = $this->registerUser($app, 'plain-user@example.com');
        $app = $this->loginAs($app, $user);

        $response = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes',
        ));
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/v2/event/test-event-slug', $response->getHeaderLine('Location'));
    }

    public function testIstAdminDeniedLandsOnRoleDashboard(): void
    {
        $app = $this->getTestApp();
        $app = $this->createLoggedAdmin($app, 'ist-admin-denied@example.com', UserRole::IstAdmin);

        $response = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes',
        ));
        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/v2/event/test-event-slug', $response->getHeaderLine('Location'));
    }

    private function findByName(ProgrammeRepository $programmeRepository, Event $event, string $name): ?Programme
    {
        foreach ($programmeRepository->findActiveForEvent($event) as $candidate) {
            if ($candidate->name === $name) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createProgramme(
        App $app,
        string $name,
        ?ProgrammeSection $section,
        ?int $capacity,
        bool $isAutoenrolled = false,
    ): Programme {
        $programmeRepository = $this->getService($app, ProgrammeRepository::class);
        $eventRepository = $this->getService($app, EventRepository::class);

        $programme = new Programme();
        $programme->name = $name;
        $programme->description = 'description';
        $programme->start = DateTimeUtils::getDateTime('2027-06-05 10:00');
        $programme->end = DateTimeUtils::getDateTime('2027-06-05 12:00');
        $programme->capacity = $capacity;
        $programme->isAutoenrolled = $isAutoenrolled;
        $programme->event = $eventRepository->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $programme->section = $section
            ?? $this->createProgrammeSection($app->getContainer(), $programme->event);
        $programme->roles = [ParticipantRole::Ist];
        $programmeRepository->persist($programme);

        return $programme;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createNamedEnrolee(App $app, Programme $programme, string $email): Participant
    {
        $ist = $this->createPaidIstWithEmail($app, $email);
        $ist->firstName = 'Detailo';
        $ist->lastName = 'Enrolee';
        $this->getService($app, ParticipantRepository::class)->persist($ist);
        $this->getService($app, ProgrammeEnrolmentService::class)->adminAssign($programme, $ist);

        return $ist;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createPaidProgramme(App $app, Event $event): Programme
    {
        $programme = new Programme();
        $programme->name = 'Lezení';
        $programme->description = 'description';
        $programme->start = DateTimeUtils::getDateTime('+30 days');
        $programme->end = DateTimeUtils::getDateTime('+30 days')->modify('+2 hours');
        $programme->capacity = 10;
        $programme->isAutoenrolled = false;
        $programme->event = $event;
        $programme->section = $this->createProgrammeSection($app->getContainer(), $event);
        $programme->roles = ParticipantRole::all();
        $programme->prices = ['ist' => 150, 'pp' => 100];
        $this->getService($app, ProgrammeRepository::class)->persist($programme);

        return $programme;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function assignPayingIsts(App $app, Event $event, Programme $programme, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->getService($app, ProgrammeEnrolmentService::class)
                ->adminAssign($programme, $this->createPaidIstOnEvent($app, $event, 'payer'));
        }
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function fetchDetailAsAdmin(App $app, Event $event, Programme $programme): string
    {
        $path = $this->urlFor($app, 'admin-programme-detail', $event, ['programmeId' => (string)$programme->id]);
        $response = $this->loginAdminForEvent($app, $event)->handle($this->createRequest($path));
        self::assertSame(200, $response->getStatusCode());

        return (string)$response->getBody();
    }

    /**
     * @param App<ContainerInterface> $app
     * @param array<string, string> $arguments
     */
    private function fetchAsAdmin(App $app, Event $event, string $routeName, array $arguments = []): string
    {
        $response = $this->loginAdminForEvent($app, $event)
            ->handle($this->createRequest($this->urlFor($app, $routeName, $event, $arguments)));
        self::assertSame(200, $response->getStatusCode());

        return (string)$response->getBody();
    }

    /**
     * @param App<ContainerInterface> $app
     * @return list<string>
     */
    private function findOverviewQueriesAboutOrders(App $app, Event $event): array
    {
        $adminApp = $this->loginAdminForEvent($app, $event);
        $queries = $this->attachQueryCounter($adminApp);
        $adminApp->handle($this->createRequest($this->urlFor($app, 'admin-programmes', $event)));
        self::assertNotSame([], $queries->getArrayCopy());

        return array_values(array_filter(
            $queries->getArrayCopy(),
            static fn (string $query): bool => str_contains($query, 'participant_order'),
        ));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function countDetailQueries(App $app, Event $event, Programme $programme): int
    {
        $adminApp = $this->loginAdminForEvent($app, $event);

        return $this->countQueriesOf($adminApp, $this->attachQueryCounter($adminApp), $this->createRequest(
            $this->urlFor($app, 'admin-programme-detail', $event, ['programmeId' => (string)$programme->id]),
        ));
    }

    /**
     * @param list<string> $texts
     * @return list<string>
     */
    private function findInRow(string $body, Participant $participant, array $texts): array
    {
        $start = strpos($body, '/admin/' . $participant->id . '/mend"');
        self::assertNotFalse($start, 'participant ' . $participant->id . ' is not in the list');
        $end = strpos($body, '</form>', $start);
        self::assertNotFalse($end);
        $row = substr($body, $start, $end - $start);

        return array_values(array_filter($texts, static fn (string $text): bool => str_contains($row, $text)));
    }

    /**
     * @param App<ContainerInterface> $app
     * @param list<string> $roles
     * @param array<string, string> $prices
     * @param array<string, string> $overrides
     */
    private function savePricedProgramme(
        App $app,
        Event $event,
        ProgrammeSection $section,
        array $roles,
        array $prices,
        array $overrides = [],
    ): Programme {
        $response = $app->handle($this->createRequest(
            '/v2/event/' . $event->slug . '/admin/programmes/new',
            'POST',
            [
                'name' => 'priced programme',
                'description' => 'desc',
                'newPlaceName' => 'tent A',
                'start' => '2027-06-05T10:00',
                'end' => '2027-06-05T12:00',
                'capacity' => '5',
                'sectionId' => (string)$section->id,
                'roles' => $roles,
                'prices' => $prices,
                ...$overrides,
            ],
        ));
        self::assertSame(302, $response->getStatusCode());

        $programme = $this->findByName(
            $this->getService($app, ProgrammeRepository::class),
            $event,
            'priced programme',
        );
        self::assertNotNull($programme);

        return $programme;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function saveWithoutCapacity(App $app, Programme $programme): void
    {
        $response = $app->handle($this->createRequest(
            '/v2/event/test-event-slug/admin/programmes/' . $programme->id . '/edit',
            'POST',
            $this->programmeBody(
                $app,
                $programme->name,
                '2027-06-05T10:00',
                '2027-06-05T12:00',
                ['capacity' => ''],
            ),
        ));

        self::assertSame(302, $response->getStatusCode());
    }

    private function extractOverviewCard(string $body, Programme $programme): string
    {
        $cardStart = strpos($body, '/admin/programmes/' . $programme->id . '">');
        self::assertNotFalse($cardStart, 'card of programme ' . $programme->id . ' not found');
        $cardEnd = strpos($body, 'class="card"', $cardStart);

        return substr($body, $cardStart, $cardEnd === false ? null : $cardEnd - $cardStart);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function attachImage(App $app, Programme $programme): string
    {
        $storedFilename = bin2hex(random_bytes(16));
        $image = new ProgrammeImage();
        $image->programme = $programme;
        $image->filename = $storedFilename;
        $image->thumbFilename = null;
        $image->alt = '';
        $image->sortOrder = 0;
        $this->getService($app, ProgrammeImageRepository::class)->persist($image);

        $uploadPath = __DIR__ . '/../../uploads/' . $storedFilename;
        imagepng(imagecreatetruecolor(1, 1), $uploadPath);

        return $uploadPath;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function closeProgrammeWindow(App $app): void
    {
        $eventRepository = $this->getService($app, EventRepository::class);
        $event = $eventRepository->getOneBy(['slug' => self::TEST_EVENT_SLUG]);
        $event->programmeEnrolmentStart = null;
        $event->programmeEnrolmentEnd = null;
        $eventRepository->persist($event);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createPaidIstWithEmail(App $app, string $email): Participant
    {
        $user = $this->registerUser($app, $email);
        $userService = $this->getService($app, UserService::class);
        $participant = $userService->createParticipantSetRole($user, 'ist');

        $userRepository = $this->getService($app, UserRepository::class);
        $user = $userRepository->get($user->id);
        $user->status = UserStatus::Paid;
        $userRepository->persist($user);

        return $participant;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function assertEndsOnDetail(
        App $app,
        FollowedRequest $followed,
        Programme $programme,
        string $type,
        string $translationKey,
    ): void {
        self::assertSame(200, $followed->response->getStatusCode());
        self::assertSame(
            $this->urlFor(
                $app,
                'admin-programme-detail',
                $this->getEvent($app),
                ['programmeId' => (string)$programme->id],
            ),
            $followed->finalPath(),
        );
        self::assertSame(
            [['type' => $type, 'message' => $this->translate($app, $translationKey)]],
            $followed->shownMessages,
        );
    }

    /**
     * @param App<ContainerInterface> $app
     * @return App<ContainerInterface>
     */
    private function createLoggedAdmin(App $app, string $email, UserRole $role = UserRole::Admin): App
    {
        $user = $this->registerUser($app, $email);
        $userRepository = $this->getService($app, UserRepository::class);
        $user->role = $role;
        $userRepository->persist($user);

        return $this->loginAs($app, $user);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function registerUser(App $app, string $email): User
    {
        $userService = $this->getService($app, UserService::class);
        $eventRepository = $this->getService($app, EventRepository::class);

        $event = $eventRepository->findBySlug(self::TEST_EVENT_SLUG);
        if ($event === null) {
            $event = $eventRepository->get(1);
        }

        return $userService->registerEmailUser($email, $event);
    }

    /**
     * @param App<ContainerInterface> $app
     * @return App<ContainerInterface>
     */
    private function loginAs(App $app, User $user): App
    {
        $loginTokenRepository = $this->getService($app, LoginTokenRepository::class);

        $loginToken = new LoginToken();
        $loginToken->token = bin2hex(random_bytes(16));
        $loginToken->user = $user;
        $loginToken->used = false;
        $loginTokenRepository->persist($loginToken);

        $response = $app->handle($this->createRequest(
            '/v2/event/' . self::TEST_EVENT_SLUG . '/tryLogin/' . $loginToken->token,
        ));
        self::assertSame(302, $response->getStatusCode());

        // the container (and the UserRegeneration singleton reading $_SESSION at construction
        // time) is scoped to one $app instance, so a fresh one is needed to pick up the login
        return $this->getTestApp(false);
    }
}
