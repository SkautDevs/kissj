<?php

declare(strict_types=1);

namespace Tests\Functional;

use ArrayObject;
use Dibi\Event as DibiEvent;
use kissj\Event\Event;
use kissj\Participant\Admin\SubcampAssignmentService;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\Troop\TroopLeader;
use kissj\User\UserRepository;
use kissj\User\UserRole;
use kissj\User\UserStatus;
use LeanMapper\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Tests\AppTestCase;

class SubcampAssignmentTest extends AppTestCase
{
    private const string HEADER = "id\tpatrolName\tfirstName\tlastName\tmembers\tsubcamp";

    public function testDownloadListsGroupLeadersWithMembersAndSubcamp(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $leader = $this->createLeader($app, $event, 'Vlci', 'green', 3);
        $cancelled = $this->createLeader($app, $event, 'Zrušení', null, 0);
        $this->setUserStatus($app, $cancelled, UserStatus::Cancelled);
        $ist = $this->createParticipantWithRole($app->getContainer(), 'ist', $event);
        $app = $this->loginAdminForEvent($app, $event);

        $response = $app->handle($this->createRequest('/v2/event/obrok37/admin/export/subcampAssignment'));
        $body = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('text/csv', $response->getHeaderLine('Content-Type'));
        self::assertStringContainsString(
            'obrok37_subcamp_assignment_',
            $response->getHeaderLine('Content-Disposition'),
        );
        self::assertSame(
            "\u{FEFF}id,patrolName,firstName,lastName,members,subcamp\n" . $leader->id . ",Vlci,Jan,Vlci,4,green\n",
            $body,
        );
        self::assertStringNotContainsString($cancelled->id . ',', $body);
        self::assertStringNotContainsString($ist->id . ',', $body);
    }

    public function testCancelledTroopParticipantIsNotCountedInMembersOrHeadcounts(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $leader = $this->createLeader($app, $event, 'Vlci', 'green', 2);
        $cancelled = $this->createParticipantWithRole($app->getContainer(), 'tp', $event);
        $this->tieToTroop($app, $cancelled, $leader);
        $this->setUserStatus($app, $cancelled, UserStatus::Cancelled);
        $app = $this->loginAdminForEvent($app, $event);

        $download = (string)$app->handle($this->createRequest('/v2/event/obrok37/admin/export/subcampAssignment'))
            ->getBody();
        $body = $this->postRunBody(
            $app,
            $event,
            self::HEADER . "\n" . $leader->id . "\tVlci\tJan\tVlci\t3\t",
            'preview',
        );

        self::assertStringContainsString("\n" . $leader->id . ",Vlci,Jan,Vlci,3,green\n", $download);
        self::assertStringContainsString('Bez subcampu 3', $body);
    }

    public function testMemberCountQueriesDoNotGrowWithTheNumberOfLeaders(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $service = $this->getService($app, SubcampAssignmentService::class);
        $queries = new ArrayObject();
        $this->getService($app, Connection::class)->onEvent[] = static function (DibiEvent $dibiEvent) use (
            $queries,
        ): void {
            $queries->append($dibiEvent->sql);
        };

        $this->createLeader($app, $event, 'Vlci', null, 1);
        $queries->exchangeArray([]);
        $service->getSheetRows($event);
        $queriesForOneLeader = $queries->getArrayCopy();
        $this->createLeader($app, $event, 'Lišky', null, 2);
        $this->createLeader($app, $event, 'Sovy', null, 1);
        $queries->exchangeArray([]);
        $service->getSheetRows($event);

        self::assertCount(3, $queriesForOneLeader);
        self::assertCount(count($queriesForOneLeader), $queries);
    }

    public function testBackslashBeforeQuoteInTroopNameRoundTripsUnchanged(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $this->createLeader($app, $event, 'Vlci \\"', 'green', 0);
        $app = $this->loginAdminForEvent($app, $event);
        $download = (string)$app->handle($this->createRequest('/v2/event/obrok37/admin/export/subcampAssignment'))
            ->getBody();

        $body = $this->postRunBody($app, $event, $download, 'preview');

        self::assertStringContainsString(
            $this->translated($app, 'subcampAssignment.summary', ['%changed%' => '0', '%unchanged%' => '1']),
            $body,
        );
        self::assertStringNotContainsString($this->translate($app, 'subcampAssignment.problemsTitle'), $body);
    }

    public function testDownloadedSheetPastedBackPreviewsAsUnchanged(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $this->createLeader($app, $event, '=HYPERLINK(1)', 'green', 1);
        $this->createLeader($app, $event, 'Bez', null, 0);
        $app = $this->loginAdminForEvent($app, $event);
        $download = (string)$app->handle($this->createRequest('/v2/event/obrok37/admin/export/subcampAssignment'))
            ->getBody();

        $body = $this->postRunBody($app, $event, $download, 'preview');

        self::assertStringContainsString(
            $this->translated($app, 'subcampAssignment.summary', ['%changed%' => '0', '%unchanged%' => '2']),
            $body,
        );
        self::assertStringNotContainsString($this->translate($app, 'subcampAssignment.problemsTitle'), $body);
        self::assertStringNotContainsString('value="apply"', $body);
    }

    public function testPageShowsHeaderSubcampLegendAndDownloadLink(): void
    {
        $app = $this->getTestApp();
        $app = $this->loginAdminForEvent($app, $this->getObrokTestEvent($app));

        $response = $app->handle($this->createRequest('/v2/event/obrok37/admin/subcampAssignment'));
        $body = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Přiřazení subcampů', $body);
        self::assertStringContainsString('<code>id,patrolName,firstName,lastName,members,subcamp</code>', $body);
        self::assertStringContainsString('<code>orange</code> Oranžový', $body);
        self::assertStringContainsString('<code>white</code> Bílý', $body);
        self::assertStringContainsString('href="/v2/event/obrok37/admin/export/subcampAssignment"', $body);
        self::assertStringContainsString('Stáhnout seznam vedoucích skupin', $body);
        self::assertStringContainsString('name="csv"', $body);
        self::assertStringNotContainsString('value="apply"', $body);
    }

    public function testPreviewListsChangesAndHeadcountsAfterSavingWithoutWriting(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $toOrange = $this->createLeader($app, $event, 'Vlci', null, 3);
        $staysGreen = $this->createLeader($app, $event, 'Lišky', 'green', 0);
        $cleared = $this->createLeader($app, $event, 'Sovy', 'purple', 1);
        $app = $this->loginAdminForEvent($app, $event);
        $csv = self::HEADER
            . "\n" . $toOrange->id . "\tVlci\tJan\tVlci\t4\torange"
            . "\n" . $staysGreen->id . "\tLišky\tJan\tLišky\t1\tgreen"
            . "\n" . $cleared->id . "\tSovy\tJan\tSovy\t2\t";

        $body = $this->postRunBody($app, $event, $csv, 'preview');

        self::assertStringContainsString(
            $this->translated($app, 'subcampAssignment.summary', ['%changed%' => '2', '%unchanged%' => '1']),
            $body,
        );
        self::assertStringContainsString('#' . $toOrange->id . ', Vlci (Jan Vlci): Bez subcampu → Oranžový', $body);
        self::assertStringContainsString('#' . $cleared->id . ', Sovy (Jan Sovy): Fialový → Bez subcampu', $body);
        self::assertStringContainsString('Počty lidí v subcampech po uložení', $body);
        self::assertStringContainsString('Oranžový 4', $body);
        self::assertStringContainsString('Zelený 1', $body);
        self::assertStringContainsString('Fialový 0', $body);
        self::assertStringContainsString('Bílý 0', $body);
        self::assertStringContainsString('Bez subcampu 2', $body);
        self::assertStringContainsString('value="apply"', $body);
        self::assertStringContainsString(
            'name="fingerprint" value="' . $this->fingerprintOf($app, $event, $csv) . '"',
            $body,
        );
        self::assertNull($this->getFreshParticipant($app, $toOrange)->subcamp);
        self::assertSame('purple', $this->getFreshParticipant($app, $cleared)->subcamp);
    }

    public function testInvalidHeaderIsTheOnlyProblem(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $leader = $this->createLeader($app, $event, 'Vlci', null, 0);

        $preview = $this->getService($app, SubcampAssignmentService::class)->preview(
            $event,
            "id\tname\tsubcamp\n" . $leader->id . "\tVlci\torange",
        );

        self::assertCount(1, $preview->problems);
        self::assertSame(
            [1, 'invalidHeader', "id\tname\tsubcamp"],
            [$preview->problems[0]->rowNumber, $preview->problems[0]->type->value, $preview->problems[0]->value],
        );
        self::assertSame([], $preview->changes);
        self::assertFalse($preview->canApply());
    }

    public function testProblemsRefuseApplyAndWriteNothing(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $valid = $this->createLeader($app, $event, 'Vlci', null, 0);
        $troopParticipant = $this->createParticipantWithRole($app->getContainer(), 'tp', $event);
        $ist = $this->createParticipantWithRole($app->getContainer(), 'ist', $event);
        $otherEvent = $this->getTypedTestEvent($app, 'obrok', 'obrok38');
        $otherEventLeader = $this->createLeader($app, $otherEvent, 'Cizí', null, 0);
        $app = $this->loginAdminForEvent($app, $event);
        $csv = self::HEADER
            . "\n" . $valid->id . "\tVlci\tJan\tVlci\t1\torange"
            . "\n999999\tX\tX\tX\t1\torange"
            . "\n" . $troopParticipant->id . "\tX\tX\tX\t1\torange"
            . "\n" . $ist->id . "\tX\tX\tX\t1\torange"
            . "\n" . $otherEventLeader->id . "\tCizí\tJan\tCizí\t1\torange"
            . "\n" . $valid->id . "\tVlci\tJan\tVlci\t1\tblue"
            . "\nabc\tX\tX\tX\t1\torange";

        $body = $this->postRunBody($app, $event, $csv, 'apply');

        foreach (['999999', (string)$troopParticipant->id, (string)$ist->id, (string)$otherEventLeader->id] as $id) {
            self::assertStringContainsString(
                $this->translated($app, 'subcampAssignment.problem.unknownId', ['%value%' => $id]),
                $body,
            );
        }
        self::assertStringContainsString(
            $this->translated($app, 'subcampAssignment.problem.duplicateId', ['%value%' => (string)$valid->id]),
            $body,
        );
        self::assertStringContainsString(
            $this->translated($app, 'subcampAssignment.problem.unknownSubcamp', ['%value%' => 'blue']),
            $body,
        );
        self::assertStringContainsString(
            $this->translated($app, 'subcampAssignment.problem.invalidId', ['%value%' => 'abc']),
            $body,
        );
        self::assertStringNotContainsString('value="apply"', $body);
        self::assertNull($this->getFreshParticipant($app, $valid)->subcamp);
        self::assertNull($this->getFreshParticipant($app, $otherEventLeader)->subcamp);
        self::assertSame([], $this->flashed($app));
        self::assertSame([], $this->getLoggedContexts('Applied subcamp assignment'));
    }

    public function testApplyWritesAndClearsSubcampsLogsFlashesAndRedirects(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $toOrange = $this->createLeader($app, $event, 'Vlci', null, 3);
        $cleared = $this->createLeader($app, $event, 'Sovy', 'purple', 0);
        $app = $this->loginAdminForEvent($app, $event);
        $csv = self::HEADER
            . "\n" . $toOrange->id . "\tVlci\tJan\tVlci\t4\torange"
            . "\n" . $cleared->id . "\tSovy\tJan\tSovy\t1\t";

        $response = $this->postRun($app, $event, $csv, 'apply', $this->fingerprintOf($app, $event, $csv));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/v2/event/obrok37/admin/subcampAssignment', $response->getHeaderLine('Location'));
        self::assertSame(['Subcampy uloženy (2)'], $this->flashed($app));
        self::assertSame('orange', $this->getFreshParticipant($app, $toOrange)->subcamp);
        self::assertNull($this->getFreshParticipant($app, $cleared)->subcamp);
        $userId = $this->getService($app, UserRepository::class)->getOneBy(['email' => 'admin@example.com'])->id;
        self::assertSame(
            [['changedCount' => 2, 'userId' => $userId]],
            array_map(
                static fn (array $context): array => array_intersect_key(
                    $context,
                    array_flip(['changedCount', 'userId']),
                ),
                $this->getLoggedContexts('Applied subcamp assignment'),
            ),
        );
    }

    public function testApplyAfterTheLeaderChangedSincePreviewWritesNothing(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $leader = $this->createLeader($app, $event, 'Vlci', null, 0);
        $app = $this->loginAdminForEvent($app, $event);
        $csv = self::HEADER . "\n" . $leader->id . "\tVlci\tJan\tVlci\t1\torange";
        $oldFingerprint = $this->fingerprintOf($app, $event, $csv);

        $freshLeader = $this->getFreshParticipant($app, $leader);
        $freshLeader->subcamp = 'white';
        $this->getService($app, ParticipantRepository::class)->persist($freshLeader);
        $response = $this->postRun($app, $event, $csv, 'apply', $oldFingerprint);
        $body = (string)$response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString($this->translate($app, 'subcampAssignment.staleNote'), $body);
        self::assertStringContainsString('Bílý → Oranžový', $body);
        self::assertSame('white', $this->getFreshParticipant($app, $leader)->subcamp);
        self::assertSame([], $this->flashed($app));
        self::assertSame([], $this->getLoggedContexts('Applied subcamp assignment'));
    }

    #[DataProvider('subAdminProvider')]
    public function testSubAdminIsRefusedOnAllThreeRoutes(UserRole $role): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $leader = $this->createLeader($app, $event, 'Vlci', null, 0);
        $csv = self::HEADER . "\n" . $leader->id . "\tVlci\tJan\tVlci\t1\torange";
        $fingerprint = $this->fingerprintOf($app, $event, $csv);
        $app = $this->loginAdminForEvent($app, $event, $role);

        $pageResponse = $app->handle($this->createRequest('/v2/event/obrok37/admin/subcampAssignment'));
        $downloadResponse = $app->handle($this->createRequest('/v2/event/obrok37/admin/export/subcampAssignment'));
        $runResponse = $this->postRun($app, $event, $csv, 'apply', $fingerprint);

        self::assertSame(302, $pageResponse->getStatusCode());
        self::assertSame(302, $downloadResponse->getStatusCode());
        self::assertSame(302, $runResponse->getStatusCode());
        self::assertStringNotContainsString('subcampAssignment', $runResponse->getHeaderLine('Location'));
        self::assertNull($this->getFreshParticipant($app, $leader)->subcamp);
    }

    /**
     * @return array<string, array{UserRole}>
     */
    public static function subAdminProvider(): array
    {
        return [
            'ist admin' => [UserRole::IstAdmin],
            'contingent admin' => [UserRole::ContingentAdminCs],
            'programme admin' => [UserRole::ProgrammeAdmin],
        ];
    }

    public function testFullAdminIsRefusedOnAllThreeRoutesOnNavigamus(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $app = $this->loginAdminForEvent($app, $event);

        $pageResponse = $app->handle($this->createRequest('/v2/event/navigamus37/admin/subcampAssignment'));
        $downloadResponse = $app->handle($this->createRequest('/v2/event/navigamus37/admin/export/subcampAssignment'));
        $runResponse = $this->postRun($app, $event, self::HEADER, 'preview', '');

        $this->assertRedirectedToAdminDashboard($app, $event, $pageResponse);
        $this->assertRedirectedToAdminDashboard($app, $event, $downloadResponse);
        $this->assertRedirectedToAdminDashboard($app, $event, $runResponse);
        self::assertContains($this->translate($app, 'flash.error.subcampAssignmentNotAllowed'), $this->flashed($app));
    }

    public function testDashboardLinkIsShownToFullAdminOnObrok(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);

        self::assertStringContainsString(
            'href="/v2/event/obrok37/admin/subcampAssignment"',
            $this->fetchDashboardAs($app, $event, UserRole::Admin),
        );
    }

    #[DataProvider('dashboardWithoutLinkProvider')]
    public function testDashboardLinkIsHidden(string $eventType, UserRole $role): void
    {
        $app = $this->getTestApp();
        $event = $this->getTypedTestEvent($app, $eventType, $eventType . '37');

        self::assertStringNotContainsString(
            '/admin/subcampAssignment',
            $this->fetchDashboardAs($app, $event, $role),
        );
    }

    /**
     * @return array<string, array{string, UserRole}>
     */
    public static function dashboardWithoutLinkProvider(): array
    {
        return [
            'ist admin on obrok' => ['obrok', UserRole::IstAdmin],
            'contingent admin on obrok' => ['obrok', UserRole::ContingentAdminCs],
            'full admin on navigamus' => ['navigamus', UserRole::Admin],
            'full admin on an event without subcamps' => ['default', UserRole::Admin],
        ];
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createLeader(
        App $app,
        Event $event,
        string $patrolName,
        ?string $subcamp,
        int $troopParticipantCount,
    ): TroopLeader {
        $leader = $this->getFreshParticipant(
            $app,
            $this->createParticipantWithRole($app->getContainer(), 'tl', $event),
        );
        self::assertInstanceOf(TroopLeader::class, $leader);
        $leader->patrolName = $patrolName;
        $leader->firstName = 'Jan';
        $leader->lastName = $patrolName;
        $leader->subcamp = $subcamp;
        $this->getService($app, ParticipantRepository::class)->persist($leader);

        for ($i = 0; $i < $troopParticipantCount; $i++) {
            $this->tieToTroop($app, $this->createParticipantWithRole($app->getContainer(), 'tp', $event), $leader);
        }

        return $leader;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function setUserStatus(App $app, Participant $participant, UserStatus $status): void
    {
        $user = $participant->getUserButNotNull();
        $user->status = $status;
        $this->getService($app, UserRepository::class)->persist($user);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function fetchDashboardAs(App $app, Event $event, UserRole $role): string
    {
        $app = $this->loginAdminForEvent($app, $event, $role);
        $response = $app->handle($this->createRequest('/v2/event/' . $event->slug . '/admin/dashboard'));
        self::assertSame(200, $response->getStatusCode());

        return (string)$response->getBody();
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function postRunBody(App $app, Event $event, string $csv, string $action): string
    {
        $response = $this->postRun($app, $event, $csv, $action, $this->fingerprintOf($app, $event, $csv));
        self::assertSame(200, $response->getStatusCode());

        return (string)$response->getBody();
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function postRun(
        App $app,
        Event $event,
        string $csv,
        string $action,
        string $fingerprint,
    ): ResponseInterface {
        return $app->handle($this->createRequest(
            '/v2/event/' . $event->slug . '/admin/subcampAssignment',
            'POST',
            ['csv' => $csv, 'action' => $action, 'fingerprint' => $fingerprint],
        ));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function fingerprintOf(App $app, Event $event, string $csv): string
    {
        return $this->getService($app, SubcampAssignmentService::class)->preview($event, $csv)->fingerprint;
    }

    /**
     * @param App<ContainerInterface> $app
     * @param array<string, string> $parameters
     */
    private function translated(App $app, string $key, array $parameters): string
    {
        return strtr($this->translate($app, $key), $parameters);
    }
}
