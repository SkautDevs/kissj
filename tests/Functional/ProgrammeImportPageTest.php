<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Participant\ParticipantRole;
use kissj\Programme\Import\ProgrammeImportService;
use kissj\Programme\Place\ProgrammePlace;
use kissj\Programme\Place\ProgrammePlaceService;
use kissj\Programme\ProgrammeData;
use kissj\Programme\ProgrammeRepository;
use kissj\Programme\ProgrammeSection;
use kissj\Programme\ProgrammeService;
use kissj\User\UserRepository;
use kissj\User\UserRole;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Tests\AppTestCase;

class ProgrammeImportPageTest extends AppTestCase
{
    private const string BASE_URL = '/v2/event/test-event-slug';
    private const string HEADER = "id\tname\tdescription\tsection\tplace\tstart\tend\tcapacity\t"
        . "isAutoenrolled\troles\tsubcamps";

    public function testProgrammeListDownloadKeepsLineBreaksAndGuardsFormulas(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $programmeService = $this->getService($app, ProgrammeService::class);
        $formula = $programmeService->createProgramme(
            $event,
            $this->data('=HYPERLINK(1)', "Odrážky:\n- jedna", $section),
        );
        $path = $programmeService->createProgramme($event, $this->data('Cesta', 'C:\\dir\\"x"', $section));
        $app = $this->loginAdminForEvent($app, $event, UserRole::ProgrammeAdmin);

        $response = $app->handle($this->createRequest(self::BASE_URL . '/admin/export/programmes-list'));
        $body = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('text/csv', $response->getHeaderLine('Content-Type'));
        self::assertStringContainsString(
            'test-event-slug_programmes_list_',
            $response->getHeaderLine('Content-Disposition'),
        );
        self::assertStringStartsWith(
            "\u{FEFF}id,name,description,section,place,start,end,capacity,isAutoenrolled,roles,subcamps\n",
            $body,
        );
        self::assertStringContainsString($formula->id . ",'=HYPERLINK(1),\"Odrážky:\n- jedna\",Hry,", $body);
        self::assertStringContainsString($path->id . ',Cesta,"C:\\dir\\""x""",Hry,', $body);
    }

    public function testOverviewLinksToProgrammeListDownload(): void
    {
        $app = $this->getTestApp();
        $app = $this->loginAdminForEvent($app, $this->getEvent($app), UserRole::ProgrammeAdmin);

        $body = (string)$app->handle($this->createRequest(self::BASE_URL . '/admin/programmes'))->getBody();

        self::assertStringContainsString('href="' . self::BASE_URL . '/admin/export/programmes-list"', $body);
    }

    public function testProgrammeListDownloadIsDeniedToIstAdmin(): void
    {
        $app = $this->getTestApp();
        $app = $this->loginAdminForEvent($app, $this->getEvent($app), UserRole::IstAdmin);

        $response = $app->handle($this->createRequest(self::BASE_URL . '/admin/export/programmes-list'));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame(self::BASE_URL, $response->getHeaderLine('Location'));
    }

    public function testImportPageShowsHeaderRoleLegendAndDownloadLink(): void
    {
        $app = $this->getTestApp();
        $app = $this->loginAdminForEvent($app, $this->getEvent($app), UserRole::ProgrammeAdmin);

        $response = $app->handle($this->createRequest(self::BASE_URL . '/admin/programmes/import'));
        $body = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString(
            'id,name,description,section,place,start,end,capacity,isAutoenrolled,roles,subcamps',
            $body,
        );
        self::assertStringContainsString('<code>pl</code> ' . $this->translate($app, 'role.pl'), $body);
        self::assertStringContainsString('<code>ttp</code> ' . $this->translate($app, 'role.ttp'), $body);
        self::assertStringContainsString('href="' . self::BASE_URL . '/admin/export/programmes-list"', $body);
        self::assertStringContainsString('name="csv"', $body);
        self::assertStringNotContainsString('value="apply"', $body);
    }

    public function testImportPageListsSubcampCodesWithLabelsOnAnEventWithSubcamps(): void
    {
        $app = $this->getTestApp();
        $app = $this->loginAdminForEvent($app, $this->getObrokTestEvent($app), UserRole::ProgrammeAdmin);

        $body = (string)$app->handle($this->createRequest('/v2/event/obrok37/admin/programmes/import'))->getBody();

        self::assertStringContainsString('<code>orange</code> Oranžový', $body);
        self::assertStringContainsString('<code>white</code> Bílý', $body);
        self::assertStringContainsString($this->translate($app, 'programme.admin.import.subcampsLegend'), $body);
    }

    public function testImportPageHasNoSubcampLegendOnAnEventWithoutSubcamps(): void
    {
        $app = $this->getTestApp();
        $app = $this->loginAdminForEvent($app, $this->getEvent($app), UserRole::ProgrammeAdmin);

        $body = (string)$app->handle($this->createRequest(self::BASE_URL . '/admin/programmes/import'))->getBody();

        self::assertStringNotContainsString('<code>orange</code>', $body);
        self::assertStringNotContainsString($this->translate($app, 'programme.admin.import.subcampsLegend'), $body);
    }

    public function testOverviewLinksToImport(): void
    {
        $app = $this->getTestApp();
        $app = $this->loginAdminForEvent($app, $this->getEvent($app), UserRole::ProgrammeAdmin);

        $body = (string)$app->handle($this->createRequest(self::BASE_URL . '/admin/programmes'))->getBody();

        self::assertStringContainsString('href="' . self::BASE_URL . '/admin/programmes/import"', $body);
    }

    public function testPreviewWithProblemListsItAndOffersNoApply(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $app = $this->loginAdminForEvent($app, $event, UserRole::ProgrammeAdmin);

        $body = $this->postImport(
            $app,
            self::HEADER . "\n\tLezení\tpopis\tHry\t\t2027-05-19 12:00\t2027-05-19 14:00\t0\t0\tpl\t",
            'preview',
        );

        self::assertStringContainsString(
            $this->translated($app, 'programme.admin.import.row', ['%row%' => '2']),
            $body,
        );
        self::assertStringContainsString(
            $this->translated($app, 'programme.admin.import.problem.invalidCapacity', ['%value%' => '0']),
            $body,
        );
        self::assertStringNotContainsString('value="apply"', $body);
        self::assertSame([], $this->getService($app, ProgrammeRepository::class)->findActiveForEvent($event));
    }

    public function testCleanPreviewShowsChangesKeepsTextAndOffersApply(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $existing = $this->getService($app, ProgrammeService::class)
            ->createProgramme($event, $this->data('Lezení', 'popis', $section));
        $app = $this->loginAdminForEvent($app, $event, UserRole::ProgrammeAdmin);
        $csv = self::HEADER
            . "\n" . $existing->id . "\tLezení\tpopis\tHry\t\t2027-05-19 12:00\t2027-05-19 14:00\t25\t0\tpl\t"
            . "\n\tPlavání\tpopis\tHry\tNové místo\t2027-05-20 12:00\t2027-05-20 14:00\t5\t0\tpl\t";

        $body = $this->postImport($app, $csv, 'preview');

        self::assertStringContainsString(
            $this->translated(
                $app,
                'programme.admin.import.summary',
                ['%created%' => '1', '%updated%' => '1', '%unchanged%' => '0'],
            ),
            $body,
        );
        self::assertStringContainsString('Nové místo', $body);
        self::assertStringContainsString('capacity: 10 → 25', $body);
        self::assertStringContainsString('Plavání', $body);
        self::assertStringContainsString('value="apply"', $body);
        self::assertStringContainsString(
            'name="fingerprint" value="' . $this->fingerprintOf($app, $event, $csv) . '"',
            $body,
        );
        self::assertStringContainsString(
            '>' . htmlspecialchars($csv, ENT_QUOTES | ENT_SUBSTITUTE) . '</textarea>',
            $body,
        );
        self::assertSame(
            10,
            $this->getService($app, ProgrammeRepository::class)->getActiveById($existing->id, $event)->capacity,
        );
    }

    public function testApplyOverHttpWritesFlashesAndRedirectsBackToImport(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $app = $this->loginAdminForEvent($app, $event, UserRole::ProgrammeAdmin);
        $csv = self::HEADER . "\n\tLezení\tpopis\tHry\t\t2027-05-19 12:00\t2027-05-19 14:00\t10\t0\tpl\t";

        $response = $this->postImportResponse($app, $csv, 'apply', $this->fingerprintOf($app, $event, $csv));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame(self::BASE_URL . '/admin/programmes/import', $response->getHeaderLine('Location'));
        self::assertSame(
            [$this->translated(
                $app,
                'flash.success.programmeImportApplied',
                ['%created%' => '1', '%updated%' => '0'],
            )],
            $this->flashed($app),
        );
        self::assertCount(1, $this->getService($app, ProgrammeRepository::class)->findActiveForEvent($event));
        $userId = $this->getService($app, UserRepository::class)
            ->getOneBy(['email' => 'programmeAdmin@example.com'])->id;
        self::assertSame(
            [['createdCount' => 1, 'updatedCount' => 0, 'userId' => $userId]],
            array_map(
                static fn (array $context): array => array_intersect_key(
                    $context,
                    array_flip(['createdCount', 'updatedCount', 'userId']),
                ),
                $this->getLoggedContexts('Applied programme import'),
            ),
        );
    }

    public function testDroppedPricesAreShownInThePreviewAndAfterApplying(): void
    {
        $app = $this->getTestApp();
        $this->setEventType($app->getContainer(), 'navigamus', 'test-event-slug');
        $event = $this->getEvent($app);
        $programme = $this->getService($app, ProgrammeService::class)->createProgramme($event, $this->data(
            'Lezení',
            'popis',
            $this->createProgrammeSection($app->getContainer(), $event, 'Hry'),
            roles: [ParticipantRole::Ist, ParticipantRole::Guest],
        ));
        $programme->prices = ['ist' => 150, 'guest' => 90];
        $this->getService($app, ProgrammeRepository::class)->persist($programme);
        $app = $this->loginAdminForEvent($app, $event, UserRole::ProgrammeAdmin);
        $csv = self::HEADER . "\n" . $programme->id
            . "\tLezení\tpopis\tHry\t\t2027-05-19 12:00\t2027-05-19 14:00\t10\t0\tist\t";

        $body = $this->postImport($app, $csv, 'preview');
        $this->postImportResponse($app, $csv, 'apply', $this->fingerprintOf($app, $event, $csv));

        self::assertStringContainsString($this->translated($app, 'programme.admin.import.droppedPricesTitle'), $body);
        self::assertStringContainsString(
            '#' . $programme->id . ', Lezení: ' . $this->translated($app, 'role.guest') . ' 90 Kč',
            $body,
        );
        self::assertStringNotContainsString('150 Kč', $body);
        self::assertContains(
            $this->translated($app, 'flash.warning.programmeImportPricesDropped', ['%count%' => '1']),
            $this->flashed($app),
        );
    }

    public function testApplyWithOutdatedFingerprintWritesNothingAndShowsFreshPreview(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $app = $this->loginAdminForEvent($app, $event, UserRole::ProgrammeAdmin);
        $previewed = self::HEADER . "\n\tLezení\tpopis\tHry\t\t2027-05-19 12:00\t2027-05-19 14:00\t10\t0\tpl\t";
        $edited = self::HEADER . "\n\tPlavání\tpopis\tHry\t\t2027-05-19 12:00\t2027-05-19 14:00\t10\t0\tpl\t";

        $response = $this->postImportResponse($app, $edited, 'apply', $this->fingerprintOf($app, $event, $previewed));
        $body = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString($this->translate($app, 'programme.admin.import.staleNote'), $body);
        self::assertStringContainsString('Plavání', $body);
        self::assertStringContainsString('value="apply"', $body);
        self::assertStringContainsString('value="' . $this->fingerprintOf($app, $event, $edited) . '"', $body);
        self::assertSame([], $this->flashed($app));
        self::assertSame([], $this->getService($app, ProgrammeRepository::class)->findActiveForEvent($event));
        self::assertSame([], $this->getLoggedContexts('Applied programme import'));
    }

    public function testApplyAfterTheProgrammeChangedSincePreviewWritesNothingAndListsItAsUpdate(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $programme = $this->getService($app, ProgrammeService::class)
            ->createProgramme($event, $this->data('Lezení', 'popis', $section));
        $app = $this->loginAdminForEvent($app, $event, UserRole::ProgrammeAdmin);
        $csv = self::HEADER
            . "\n" . $programme->id . "\tLezení\tpopis\tHry\t\t2027-05-19 12:00\t2027-05-19 14:00\t10\t0\tpl\t";
        $oldFingerprint = $this->fingerprintOf($app, $event, $csv);

        $programme->capacity = 30;
        $programmeRepository = $this->getService($app, ProgrammeRepository::class);
        $programmeRepository->persist($programme);
        $response = $this->postImportResponse($app, $csv, 'apply', $oldFingerprint);
        $body = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString($this->translate($app, 'programme.admin.import.staleNote'), $body);
        self::assertStringContainsString('capacity: 30 → 10', $body);
        self::assertSame(30, $programmeRepository->getActiveById($programme->id, $event)->capacity);
        self::assertSame([], $this->getLoggedContexts('Applied programme import'));
    }

    public function testApplyOfTheSameTextWithCrlfAndLeadingNewlineStillMatches(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $app = $this->loginAdminForEvent($app, $event, UserRole::ProgrammeAdmin);
        $csv = self::HEADER . "\n\tLezení\tpopis\tHry\t\t2027-05-19 12:00\t2027-05-19 14:00\t10\t0\tpl\t";
        $browserText = "\r\n" . str_replace("\n", "\r\n", $csv);

        $response = $this->postImportResponse(
            $app,
            $browserText,
            'apply',
            $this->fingerprintOf($app, $event, $csv),
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertCount(1, $this->getService($app, ProgrammeRepository::class)->findActiveForEvent($event));
    }

    public function testApplyOverHttpWithProblemWritesNothing(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $app = $this->loginAdminForEvent($app, $event, UserRole::ProgrammeAdmin);

        $body = $this->postImport(
            $app,
            self::HEADER . "\n\tLezení\tpopis\tNeexistuje\t\t2027-05-19 12:00\t2027-05-19 14:00\t10\t0\tpl\t",
            'apply',
        );

        self::assertStringContainsString(
            $this->translated($app, 'programme.admin.import.missingSection', ['%section%' => 'Neexistuje']),
            $body,
        );
        self::assertSame([], $this->getService($app, ProgrammeRepository::class)->findActiveForEvent($event));
    }

    public function testMissingSectionIsShownOnceAndBackLinkIsAtTheTop(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $app = $this->loginAdminForEvent($app, $event, UserRole::ProgrammeAdmin);
        $row = "\tLezení\tpopis\tŽivly\t\t2027-05-19 12:00\t2027-05-19 14:00\t10\t0\tpl\t";

        $body = $this->postImport($app, self::HEADER . "\n" . $row . "\n" . $row, 'preview');

        self::assertSame(
            1,
            substr_count(
                $body,
                $this->translated($app, 'programme.admin.import.missingSection', ['%section%' => 'Živly']),
            ),
        );
        self::assertSame(1, substr_count($body, 'href="' . self::BASE_URL . '/admin/programmes"'));
        self::assertLessThan(
            strpos($body, '<textarea'),
            strpos($body, 'href="' . self::BASE_URL . '/admin/programmes"'),
        );
    }

    public function testMissingSectionRowWithoutProgrammeNameShowsOnlyTheRowLabel(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $app = $this->loginAdminForEvent($app, $event, UserRole::ProgrammeAdmin);
        $row = "\t\tpopis\tŽivly\t\t2027-05-19 12:00\t2027-05-19 14:00\t10\t0\tpl\t";

        $body = $this->postImport($app, self::HEADER . "\n" . $row, 'preview');

        $rowLabel = $this->translated($app, 'programme.admin.import.row', ['%row%' => '2']);
        self::assertMatchesRegularExpression('/<li>\s*' . preg_quote($rowLabel, '/') . '<\/li>/', $body);
    }

    public function testPasteWithoutChangesOffersNoApply(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $existing = $this->getService($app, ProgrammeService::class)
            ->createProgramme($event, $this->data('Lezení', 'popis', $section));
        $app = $this->loginAdminForEvent($app, $event, UserRole::ProgrammeAdmin);
        $unchanged = self::HEADER
            . "\n" . $existing->id . "\tLezení\tpopis\tHry\t\t2027-05-19 12:00\t2027-05-19 14:00\t10\t0\tpl\t";
        $queries = $this->attachQueryCounter($app);

        $headerOnlyBody = $this->postImport($app, self::HEADER, 'preview');
        $unchangedBody = $this->postImport($app, $unchanged, 'preview');
        $this->postImport($app, $unchanged, 'apply');

        self::assertStringNotContainsString('value="apply"', $headerOnlyBody);
        self::assertStringNotContainsString('value="apply"', $unchangedBody);
        self::assertStringContainsString(
            $this->translated(
                $app,
                'programme.admin.import.summary',
                ['%created%' => '0', '%updated%' => '0', '%unchanged%' => '1'],
            ),
            $unchangedBody,
        );
        self::assertSame(
            [],
            array_values(array_filter(
                $queries->getArrayCopy(),
                static fn (string $sql): bool => str_starts_with($sql, 'UPDATE [programme] '),
            )),
        );
    }

    public function testApplyOfAnUnchangedPasteShowsNoSuccess(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $existing = $this->getService($app, ProgrammeService::class)
            ->createProgramme($event, $this->data('Lezení', 'popis', $section));
        $app = $this->loginAdminForEvent($app, $event, UserRole::ProgrammeAdmin);

        $body = $this->postImport(
            $app,
            self::HEADER
                . "\n" . $existing->id . "\tLezení\tpopis\tHry\t\t2027-05-19 12:00\t2027-05-19 14:00\t10\t0\tpl\t",
            'apply',
        );

        self::assertSame([], $this->getLoggedContexts('Applied programme import'));
        self::assertSame([], $this->flashed($app));
        self::assertStringNotContainsString('value="apply"', $body);
    }

    public function testDownloadedFilePastedBackPreviewsAsUnchanged(): void
    {
        $app = $this->getTestApp();
        $event = $this->getEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'Hry');
        $programmeService = $this->getService($app, ProgrammeService::class);
        $place = $this->getService($app, ProgrammePlaceService::class)->findOrCreateByName($event, 'Skála');
        $programmeService->createProgramme(
            $event,
            $this->data('=HYPERLINK(1)', "Odrážky:\n- jedna", $section, $place),
        );
        $programmeService->createProgramme($event, $this->data('Cesta', 'C:\\dir\\"x"', $section, roles: []));
        $programmeService->createProgramme($event, $this->data('Odrážka', '- jen odrážka', $section));
        $app = $this->loginAdminForEvent($app, $event, UserRole::ProgrammeAdmin);
        $download = (string)$app->handle($this->createRequest(self::BASE_URL . '/admin/export/programmes-list'))
            ->getBody();

        $body = $this->postImport($app, $download, 'preview');

        self::assertStringContainsString(
            $this->translated(
                $app,
                'programme.admin.import.summary',
                ['%created%' => '0', '%updated%' => '0', '%unchanged%' => '3'],
            ),
            $body,
        );
        self::assertStringNotContainsString($this->translate($app, 'programme.admin.import.problemsTitle'), $body);
    }

    public function testImportPageIsDeniedToIstAdmin(): void
    {
        $app = $this->getTestApp();
        $app = $this->loginAdminForEvent($app, $this->getEvent($app), UserRole::IstAdmin);

        $getResponse = $app->handle($this->createRequest(self::BASE_URL . '/admin/programmes/import'));
        $postResponse = $app->handle($this->createRequest(
            self::BASE_URL . '/admin/programmes/import',
            'POST',
            ['csv' => self::HEADER, 'action' => 'apply', 'fingerprint' => ''],
        ));

        self::assertSame(302, $getResponse->getStatusCode());
        self::assertSame(self::BASE_URL, $getResponse->getHeaderLine('Location'));
        self::assertSame(302, $postResponse->getStatusCode());
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function postImport(App $app, string $csv, string $action): string
    {
        $response = $this->postImportResponse(
            $app,
            $csv,
            $action,
            $this->fingerprintOf($app, $this->getEvent($app), $csv),
        );
        self::assertSame(200, $response->getStatusCode());

        return (string)$response->getBody();
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function postImportResponse(App $app, string $csv, string $action, string $fingerprint): ResponseInterface
    {
        return $app->handle($this->createRequest(
            self::BASE_URL . '/admin/programmes/import',
            'POST',
            ['csv' => $csv, 'action' => $action, 'fingerprint' => $fingerprint],
        ));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function fingerprintOf(App $app, Event $event, string $csv): string
    {
        return $this->getService($app, ProgrammeImportService::class)->preview($event, $csv)->fingerprint;
    }

    /**
     * @param App<ContainerInterface> $app
     * @param array<string, string> $parameters
     */
    private function translated(App $app, string $key, array $parameters = []): string
    {
        return strtr($this->translate($app, $key), $parameters);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function getEvent(App $app): Event
    {
        return $this->getService($app, EventRepository::class)->getOneBy(['slug' => 'test-event-slug']);
    }

    /**
     * @param list<ParticipantRole> $roles
     */
    private function data(
        string $name,
        string $description,
        ProgrammeSection $section,
        ?ProgrammePlace $place = null,
        array $roles = [ParticipantRole::PatrolLeader],
    ): ProgrammeData {
        return new ProgrammeData(
            $name,
            $description,
            DateTimeUtils::getDateTime('2027-05-19 12:00'),
            DateTimeUtils::getDateTime('2027-05-19 14:00'),
            10,
            false,
            $roles,
            [],
            $section,
            $place,
            [],
        );
    }
}
