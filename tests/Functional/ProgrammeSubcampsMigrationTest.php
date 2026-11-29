<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Application\DateTimeUtils;
use kissj\Event\EventRepository;
use kissj\Participant\ParticipantRole;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeRepository;
use LeanMapper\Connection;
use Tests\AppTestCase;

class ProgrammeSubcampsMigrationTest extends AppTestCase
{
    private const string PREVIOUS_MIGRATION_VERSION = '20261126000001';

    public function testRollbackAndMigrateGiveExistingProgrammesNoSubcampLimit(): void
    {
        $app = $this->getTestApp();
        $connection = $this->getService($app, Connection::class);
        $event = $this->getTestSlugEvent($this->getService($app, EventRepository::class));
        $programme = new Programme();
        $programme->name = 'subcamps migration programme';
        $programme->description = 'description';
        $programme->start = DateTimeUtils::getDateTime('2027-06-05 10:00');
        $programme->end = DateTimeUtils::getDateTime('2027-06-05 12:00');
        $programme->capacity = 5;
        $programme->isAutoenrolled = false;
        $programme->event = $event;
        $programme->section = $this->createProgrammeSection($app->getContainer(), $event, 'Program');
        $programme->roles = [ParticipantRole::Ist];
        $this->getService($app, ProgrammeRepository::class)->persist($programme);

        $this->runPhinx(['command' => 'rollback', '--target' => self::PREVIOUS_MIGRATION_VERSION]);
        $this->runPhinx(['command' => 'migrate']);

        self::assertSame(
            '',
            $connection->fetchSingle('SELECT subcamps FROM programme WHERE id = %i', $programme->id),
        );
    }
}
