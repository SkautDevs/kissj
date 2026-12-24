<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRole;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeEnrolment;
use kissj\Programme\ProgrammeEnrolmentRepository;
use kissj\Programme\ProgrammeRepository;
use kissj\Programme\ProgrammeSection;
use kissj\Programme\ProgrammeSectionRepository;
use kissj\User\LoginToken;
use kissj\User\LoginTokenRepository;
use kissj\User\UserRepository;
use kissj\User\UserRole;
use kissj\User\UserService;
use kissj\User\UserStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class ProgrammeSectionAdminTest extends AppTestCase
{
    private const string SECTIONS_URL = '/v2/event/test-event-slug/admin/programmes/sections';

    public function testDescriptionKeepsLineBreaks(): void
    {
        $app = $this->createLoggedAdmin('section-admin-linebreaks@example.com');
        $name = 'multiline ' . bin2hex(random_bytes(4));

        $app->handle($this->createRequest(
            self::SECTIONS_URL,
            'POST',
            ['name' => $name, 'description' => "line one\nline two"],
        ));

        $section = $this->findSectionByName($app, $name);
        self::assertNotNull($section);
        self::assertSame("line one\nline two", $section->description);
    }

    public function testCreatesEditsAndListsSections(): void
    {
        $app = $this->createLoggedAdmin('section-admin-create@example.com');
        $suffix = bin2hex(random_bytes(4));
        $firstName = 'first ' . $suffix;
        $secondName = 'second ' . $suffix;

        $responseFirst = $app->handle($this->createRequest(
            self::SECTIONS_URL,
            'POST',
            ['name' => $firstName, 'description' => '', 'isRequired' => '1'],
        ));
        self::assertSame(302, $responseFirst->getStatusCode());
        self::assertContains($this->translate($app, 'flash.success.programmeSectionSaved'), $this->flashed($app));
        $app->handle($this->createRequest(
            self::SECTIONS_URL,
            'POST',
            ['name' => $secondName, 'description' => 'sub ' . $suffix],
        ));

        $first = $this->findSectionByName($app, $firstName);
        $second = $this->findSectionByName($app, $secondName);
        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertNull($first->description);
        self::assertTrue($first->isRequired);
        self::assertSame('sub ' . $suffix, $second->description);
        self::assertFalse($second->isRequired);

        $responseList = $app->handle($this->createRequest(self::SECTIONS_URL));
        self::assertSame(200, $responseList->getStatusCode());
        $body = (string)$responseList->getBody();
        self::assertStringContainsString($firstName, $body);
        self::assertStringContainsString($secondName, $body);
        self::assertStringContainsString('sub ' . $suffix, $body);
        $editForm = strstr($body, self::SECTIONS_URL . '/' . $second->id . '/edit"');
        self::assertIsString($editForm);
        $editForm = strstr($editForm, '</form>', true);
        self::assertIsString($editForm);
        self::assertStringContainsString('Povinný výběr', $editForm);
        self::assertStringContainsString(
            htmlspecialchars($this->translate($app, 'programme.admin.sections.requiredHelp')),
            $editForm,
        );

        $responseEdit = $app->handle($this->createRequest(
            self::SECTIONS_URL . '/' . $second->id . '/edit',
            'POST',
            ['name' => $secondName . ' renamed', 'description' => '', 'isRequired' => '1'],
        ));
        self::assertSame(302, $responseEdit->getStatusCode());
        $reloaded = $this->findSectionByName($app, $secondName . ' renamed');
        self::assertNotNull($reloaded);
        self::assertSame($second->id, $reloaded->id);
        self::assertTrue($reloaded->isRequired);
        self::assertNull($reloaded->description);
    }

    public function testEnablingExclusivityWarnsAboutOverlappingEnrolments(): void
    {
        $app = $this->createLoggedAdmin('section-admin-exclusive-conflict@example.com');
        $container = $app->getContainer();
        $event = $this->getEvent($app);
        $section = $this->createProgrammeSection($container, $event, 'becomes exclusive');
        $first = $this->createProgramme($app, $event, $section, false);
        $second = $this->createProgramme($app, $event, $section, false);
        $deleted = $this->createProgramme($app, $event, $section, true);
        $afternoon = $this->createProgramme($app, $event, $section, false);
        $afternoon->start = DateTimeUtils::getDateTime('2027-06-05 12:00');
        $afternoon->end = DateTimeUtils::getDateTime('2027-06-05 14:00');
        $this->getService($app, ProgrammeRepository::class)->persist($afternoon);

        $doubleBooked = $this->createParticipantWithRole($container, 'ist', $event);
        $singleBooked = $this->createParticipantWithRole($container, 'ist', $event);
        $withDeleted = $this->createParticipantWithRole($container, 'ist', $event);
        $withCancelledEnrolment = $this->createParticipantWithRole($container, 'ist', $event);
        $cancelled = $this->createParticipantWithRole($container, 'ist', $event);
        $this->enrol($app, $first, $doubleBooked);
        $this->enrol($app, $second, $doubleBooked);
        $this->enrol($app, $first, $singleBooked);
        $this->enrol($app, $afternoon, $singleBooked);
        $this->enrol($app, $first, $withDeleted);
        $this->enrol($app, $deleted, $withDeleted);
        $this->enrol($app, $first, $withCancelledEnrolment);
        $this->getService($app, ProgrammeEnrolmentRepository::class)
            ->softDelete($this->enrol($app, $second, $withCancelledEnrolment), DateTimeUtils::getDateTime());
        $this->enrol($app, $first, $cancelled);
        $this->enrol($app, $second, $cancelled);
        $cancelledUser = $cancelled->getUserButNotNull();
        $cancelledUser->status = UserStatus::Cancelled;
        $this->getService($app, UserRepository::class)->persist($cancelledUser);

        $response = $app->handle($this->createRequest(
            self::SECTIONS_URL . '/' . $section->id . '/edit',
            'POST',
            ['name' => 'becomes exclusive', 'description' => '', 'isRequired' => '1'],
        ));

        self::assertSame(302, $response->getStatusCode());
        $flashed = $this->flashed($app);
        self::assertContains($this->translate($app, 'flash.success.programmeSectionSaved'), $flashed);
        self::assertContains(
            str_replace('%count%', '1', $this->translate($app, 'flash.warning.programmeSectionExclusiveConflicts')),
            $flashed,
        );
        self::assertTrue($this->reloadSection($app, $section)->isRequired);
    }

    public function testEnablingExclusivityCountsOverlapsWithOtherExclusiveSections(): void
    {
        $app = $this->createLoggedAdmin('section-admin-exclusive-cross@example.com');
        $container = $app->getContainer();
        $event = $this->getEvent($app);
        $section = $this->createProgrammeSection($container, $event, 'becomes exclusive too');
        $otherExclusive = $this->createProgrammeSection($container, $event, 'already exclusive', true);
        $plain = $this->createProgrammeSection($container, $event, 'stays plain');
        $programme = $this->createProgramme($app, $event, $section, false);
        $inExclusive = $this->createProgramme($app, $event, $otherExclusive, false);
        $alsoInExclusive = $this->createProgramme($app, $event, $otherExclusive, false);
        $inPlain = $this->createProgramme($app, $event, $plain, false);

        $acrossExclusive = $this->createParticipantWithRole($container, 'ist', $event);
        $acrossPlain = $this->createParticipantWithRole($container, 'ist', $event);
        $outsideTheSection = $this->createParticipantWithRole($container, 'ist', $event);
        $this->enrol($app, $programme, $acrossExclusive);
        $this->enrol($app, $inExclusive, $acrossExclusive);
        $this->enrol($app, $programme, $acrossPlain);
        $this->enrol($app, $inPlain, $acrossPlain);
        $this->enrol($app, $inExclusive, $outsideTheSection);
        $this->enrol($app, $alsoInExclusive, $outsideTheSection);

        $app->handle($this->createRequest(
            self::SECTIONS_URL . '/' . $section->id . '/edit',
            'POST',
            ['name' => 'becomes exclusive too', 'description' => '', 'isRequired' => '1'],
        ));

        self::assertContains(
            str_replace('%count%', '1', $this->translate($app, 'flash.warning.programmeSectionExclusiveConflicts')),
            $this->flashed($app),
        );
    }

    public function testEnablingExclusivityWithoutOverlapsDoesNotWarn(): void
    {
        $app = $this->createLoggedAdmin('section-admin-exclusive-clean@example.com');
        $container = $app->getContainer();
        $event = $this->getEvent($app);
        $section = $this->createProgrammeSection($container, $event, 'clean exclusive');
        $programme = $this->createProgramme($app, $event, $section, false);
        $this->enrol($app, $programme, $this->createParticipantWithRole($container, 'ist', $event));

        $app->handle($this->createRequest(
            self::SECTIONS_URL . '/' . $section->id . '/edit',
            'POST',
            ['name' => 'clean exclusive', 'description' => '', 'isRequired' => '1'],
        ));

        self::assertSame([$this->translate($app, 'flash.success.programmeSectionSaved')], $this->flashed($app));
    }

    public function testDeleteRefusedWhileProgrammesAssigned(): void
    {
        $app = $this->createLoggedAdmin('section-admin-refuse@example.com');
        $event = $this->getEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'with deleted programme');
        $this->createProgramme($app, $event, $section, true);

        $response = $app->handle($this->createRequest(
            self::SECTIONS_URL . '/' . $section->id . '/delete',
            'POST',
        ));

        self::assertSame(302, $response->getStatusCode());
        self::assertContains(
            str_replace('%count%', '1', $this->translate($app, 'flash.error.programmeSectionHasProgrammes')),
            $this->flashed($app),
        );
        self::assertNotNull($this->getService($app, ProgrammeSectionRepository::class)
            ->findOneBy(['id' => $section->id]));
    }

    public function testOverviewCountsOnlyActiveProgrammesButDeleteCountsAll(): void
    {
        $app = $this->createLoggedAdmin('section-admin-count@example.com');
        $event = $this->getEvent($app);
        $name = 'counted section ' . bin2hex(random_bytes(4));
        $section = $this->createProgrammeSection($app->getContainer(), $event, $name);
        $this->createProgramme($app, $event, $section, false);
        $this->createProgramme($app, $event, $section, true);
        $this->createProgramme($app, $event, $section, true);
        $deletedLabel = str_replace('%count%', '2', $this->translate($app, 'programme.admin.sections.deletedCount'));

        $body = (string)$app->handle($this->createRequest(self::SECTIONS_URL))->getBody();
        self::assertSame(1, preg_match('~value="' . $name . '".*?<b>(\d+)</b>([^<]*)<~s', $body, $matches));
        self::assertSame('1', $matches[1]);
        self::assertSame($deletedLabel, trim($matches[2]));

        $app->handle($this->createRequest(self::SECTIONS_URL . '/' . $section->id . '/delete', 'POST'));
        self::assertContains(
            str_replace('%count%', '3', $this->translate($app, 'flash.error.programmeSectionHasProgrammes')),
            $this->flashed($app),
        );
        self::assertNotNull($this->getService($app, ProgrammeSectionRepository::class)
            ->findOneBy(['id' => $section->id]));
    }

    public function testOverviewOmitsDeletedCountWithoutDeletedProgrammes(): void
    {
        $app = $this->createLoggedAdmin('section-admin-count-active@example.com');
        $event = $this->getEvent($app);
        $name = 'active only section ' . bin2hex(random_bytes(4));
        $section = $this->createProgrammeSection($app->getContainer(), $event, $name);
        $this->createProgramme($app, $event, $section, false);

        $body = (string)$app->handle($this->createRequest(self::SECTIONS_URL))->getBody();
        self::assertSame(1, preg_match('~value="' . $name . '".*?<b>(\d+)</b>([^<]*)<~s', $body, $matches));
        self::assertSame('1', $matches[1]);
        self::assertSame('', trim($matches[2]));
    }

    public function testBlankNameIsRefusedOnCreateAndEdit(): void
    {
        $app = $this->createLoggedAdmin('section-admin-blank-name@example.com');
        $event = $this->getEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'keeps its name');
        $sectionCountBefore = count($this->getService($app, ProgrammeSectionRepository::class)->findForEvent($event));

        $responseCreate = $app->handle($this->createRequest(
            self::SECTIONS_URL,
            'POST',
            ['name' => '   ', 'description' => ''],
        ));
        $responseEdit = $app->handle($this->createRequest(
            self::SECTIONS_URL . '/' . $section->id . '/edit',
            'POST',
            ['name' => '', 'description' => 'new description', 'isRequired' => '1'],
        ));

        self::assertSame(302, $responseCreate->getStatusCode());
        self::assertSame(302, $responseEdit->getStatusCode());
        self::assertSame(
            array_fill(0, 2, $this->translate($app, 'flash.error.programmeSectionNameRequired')),
            $this->flashed($app),
        );
        self::assertCount(
            $sectionCountBefore,
            $this->getService($app, ProgrammeSectionRepository::class)->findForEvent($event),
        );
        $reloaded = $this->reloadSection($app, $section);
        self::assertSame('keeps its name', $reloaded->name);
        self::assertNull($reloaded->description);
        self::assertFalse($reloaded->isRequired);
    }

    public function testDeletesEmptySection(): void
    {
        $app = $this->createLoggedAdmin('section-admin-delete@example.com');
        $event = $this->getEvent($app);
        $section = $this->createProgrammeSection($app->getContainer(), $event, 'to delete');

        $response = $app->handle($this->createRequest(
            self::SECTIONS_URL . '/' . $section->id . '/delete',
            'POST',
        ));

        self::assertSame(302, $response->getStatusCode());
        self::assertContains($this->translate($app, 'flash.success.programmeSectionDeleted'), $this->flashed($app));
        self::assertNull($this->getService($app, ProgrammeSectionRepository::class)
            ->findOneBy(['id' => $section->id]));
    }

    public function testMoveUpAndDownSwapsOrder(): void
    {
        $app = $this->createLoggedAdmin('section-admin-move@example.com');
        $event = $this->getEvent($app);
        $a = $this->createProgrammeSection($app->getContainer(), $event, 'move a');
        $b = $this->createProgrammeSection($app->getContainer(), $event, 'move b');
        $c = $this->createProgrammeSection($app->getContainer(), $event, 'move c');
        $mine = [$a->id, $b->id, $c->id];

        $responseUp = $app->handle($this->createRequest(self::SECTIONS_URL . '/' . $c->id . '/move/up', 'POST'));
        self::assertSame(302, $responseUp->getStatusCode());
        self::assertSame([$a->id, $c->id, $b->id], $this->orderOf($app, $event, $mine));

        $app->handle($this->createRequest(self::SECTIONS_URL . '/' . $c->id . '/move/down', 'POST'));
        self::assertSame([$a->id, $b->id, $c->id], $this->orderOf($app, $event, $mine));
    }

    public function testMovePastTheTopIsNoop(): void
    {
        $app = $this->createLoggedAdmin('section-admin-move-top@example.com');
        $event = $this->getEvent($app);
        $this->createProgrammeSection($app->getContainer(), $event, 'some section');
        $repository = $this->getService($app, ProgrammeSectionRepository::class);
        $idsBefore = array_map(static fn (ProgrammeSection $s): int => $s->id, $repository->findForEvent($event));
        $topId = $idsBefore[0];
        $bottomId = $idsBefore[count($idsBefore) - 1];

        $responseTop = $app->handle($this->createRequest(self::SECTIONS_URL . '/' . $topId . '/move/up', 'POST'));
        $responseBottom = $app->handle($this->createRequest(
            self::SECTIONS_URL . '/' . $bottomId . '/move/down',
            'POST',
        ));

        self::assertSame(302, $responseTop->getStatusCode());
        self::assertSame(302, $responseBottom->getStatusCode());
        $idsAfter = array_map(static fn (ProgrammeSection $s): int => $s->id, $repository->findForEvent($event));
        self::assertSame($idsBefore, $idsAfter);
    }

    public function testCreateRefusesANameTakenInTheSameEvent(): void
    {
        $app = $this->createLoggedAdmin('section-admin-name-taken@example.com');
        $event = $this->getEvent($app);
        $this->createProgrammeSection($app->getContainer(), $event, 'Živly');

        $response = $app->handle(
            $this->createRequest(self::SECTIONS_URL, 'POST', ['name' => 'Živly', 'description' => '']),
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertSame([$this->translate($app, 'flash.error.programmeSectionNameTaken')], $this->flashed($app));
        self::assertNotNull($this->getService($app, ProgrammeSectionRepository::class)
            ->findForEventByName($event, 'Živly'));
    }

    public function testCreateAllowsTheSameNameInAnotherEvent(): void
    {
        $app = $this->createLoggedAdmin('section-admin-name-other-event@example.com');
        $otherEvent = $this->getSmallTestEvent($this->getService($app, EventRepository::class));
        $this->createProgrammeSection($app->getContainer(), $otherEvent, 'Živly');

        $app->handle($this->createRequest(self::SECTIONS_URL, 'POST', ['name' => 'Živly', 'description' => '']));

        self::assertNotNull($this->getService($app, ProgrammeSectionRepository::class)
            ->findForEventByName($this->getEvent($app), 'Živly'));
        self::assertNotNull($this->getService($app, ProgrammeSectionRepository::class)
            ->findForEventByName($otherEvent, 'Živly'));
    }

    public function testCreateTreatsOtherCaseAsAnotherName(): void
    {
        $app = $this->createLoggedAdmin('section-admin-name-case@example.com');
        $event = $this->getEvent($app);
        $this->createProgrammeSection($app->getContainer(), $event, 'Živly');

        $app->handle($this->createRequest(self::SECTIONS_URL, 'POST', ['name' => 'živly', 'description' => '']));

        self::assertNotNull($this->getService($app, ProgrammeSectionRepository::class)
            ->findForEventByName($event, 'Živly'));
        self::assertNotNull($this->getService($app, ProgrammeSectionRepository::class)
            ->findForEventByName($event, 'živly'));
    }

    public function testUpdateRefusesRenamingToATakenName(): void
    {
        $app = $this->createLoggedAdmin('section-admin-rename-taken@example.com');
        $event = $this->getEvent($app);
        $this->createProgrammeSection($app->getContainer(), $event, 'A');
        $second = $this->createProgrammeSection($app->getContainer(), $event, 'B');

        $response = $app->handle($this->createRequest(
            self::SECTIONS_URL . '/' . $second->id . '/edit',
            'POST',
            ['name' => 'A', 'description' => 'changed', 'isRequired' => '1'],
        ));

        self::assertSame(302, $response->getStatusCode());
        self::assertSame([$this->translate($app, 'flash.error.programmeSectionNameTaken')], $this->flashed($app));
        $reloaded = $this->reloadSection($app, $second);
        self::assertSame('B', $reloaded->name);
        self::assertNull($reloaded->description);
        self::assertFalse($reloaded->isRequired);
    }

    public function testUpdateKeepingItsOwnNameSaves(): void
    {
        $app = $this->createLoggedAdmin('section-admin-keep-name@example.com');
        $section = $this->createProgrammeSection($app->getContainer(), $this->getEvent($app), 'A');

        $app->handle($this->createRequest(
            self::SECTIONS_URL . '/' . $section->id . '/edit',
            'POST',
            ['name' => 'A', 'description' => '', 'isRequired' => '1'],
        ));

        self::assertSame([$this->translate($app, 'flash.success.programmeSectionSaved')], $this->flashed($app));
        self::assertTrue($this->reloadSection($app, $section)->isRequired);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function foreignSectionRoutes(): array
    {
        return [
            'edit' => ['/edit'],
            'move' => ['/move/up'],
            'delete' => ['/delete'],
        ];
    }

    #[DataProvider('foreignSectionRoutes')]
    public function testSectionOfAnotherEventIsNotFound(string $routeSuffix): void
    {
        $app = $this->createLoggedAdmin('section-admin-foreign@example.com');
        $otherEvent = $this->getSmallTestEvent($this->getService($app, EventRepository::class));
        $foreign = $this->createProgrammeSection($app->getContainer(), $otherEvent, 'foreign section');

        $response = $app->handle($this->createRequest(
            self::SECTIONS_URL . '/' . $foreign->id . $routeSuffix,
            'POST',
            ['name' => 'hijacked', 'description' => 'hijacked', 'isRequired' => '1'],
        ));

        self::assertSame(404, $response->getStatusCode());
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function getEvent(App $app): Event
    {
        return $this->getService($app, EventRepository::class)->getOneBy(['slug' => 'test-event-slug']);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function findSectionByName(App $app, string $name): ?ProgrammeSection
    {
        $sections = $this->getService($app, ProgrammeSectionRepository::class)->findForEvent($this->getEvent($app));
        foreach ($sections as $section) {
            if ($section->name === $name) {
                return $section;
            }
        }

        return null;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function reloadSection(App $app, ProgrammeSection $section): ProgrammeSection
    {
        $reloaded = $this->getService($app, ProgrammeSectionRepository::class)->get($section->id);
        self::assertInstanceOf(ProgrammeSection::class, $reloaded);

        return $reloaded;
    }

    /**
     * @param App<ContainerInterface> $app
     * @param list<int> $ids
     * @return list<int>
     */
    private function orderOf(App $app, Event $event, array $ids): array
    {
        $ordered = [];
        foreach ($this->getService($app, ProgrammeSectionRepository::class)->findForEvent($event) as $section) {
            if (in_array($section->id, $ids, true)) {
                $ordered[] = $section->id;
            }
        }

        return $ordered;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createProgramme(App $app, Event $event, ProgrammeSection $section, bool $softDeleted): Programme
    {
        $programme = new Programme();
        $programme->name = 'section programme';
        $programme->description = 'description';
        $programme->start = DateTimeUtils::getDateTime('2027-06-05 10:00');
        $programme->end = DateTimeUtils::getDateTime('2027-06-05 12:00');
        $programme->capacity = 5;
        $programme->isAutoenrolled = false;
        $programme->event = $event;
        $programme->section = $section;
        if ($softDeleted) {
            $programme->deletedAt = DateTimeUtils::getDateTime('2027-01-01 10:00');
        }
        $programme->roles = [ParticipantRole::Ist];
        $this->getService($app, ProgrammeRepository::class)->persist($programme);

        return $programme;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function enrol(App $app, Programme $programme, Participant $participant): ProgrammeEnrolment
    {
        $enrolment = new ProgrammeEnrolment();
        $enrolment->programme = $programme;
        $enrolment->participant = $participant;
        $this->getService($app, ProgrammeEnrolmentRepository::class)->persist($enrolment);

        return $enrolment;
    }

    /**
     * @return App<ContainerInterface>
     */
    private function createLoggedAdmin(string $email): App
    {
        $app = $this->getTestApp();
        $event = $this->getService($app, EventRepository::class)->getOneBy(['slug' => 'test-event-slug']);
        $user = $this->getService($app, UserService::class)->registerEmailUser($email, $event);
        $user->role = UserRole::Admin;
        $this->getService($app, UserRepository::class)->persist($user);

        $loginToken = new LoginToken();
        $loginToken->token = bin2hex(random_bytes(16));
        $loginToken->user = $user;
        $loginToken->used = false;
        $this->getService($app, LoginTokenRepository::class)->persist($loginToken);

        $response = $app->handle($this->createRequest('/v2/event/test-event-slug/tryLogin/' . $loginToken->token));
        self::assertSame(302, $response->getStatusCode());

        return $this->getTestApp(false);
    }
}
