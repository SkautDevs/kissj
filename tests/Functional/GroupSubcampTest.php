<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantService;
use kissj\Participant\RoleChangeResult;
use Tests\AppTestCase;

class GroupSubcampTest extends AppTestCase
{
    public function testTroopMemberReadsLeaderSubcampNotOwn(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $leader = $this->createParticipantWithRole($app->getContainer(), 'tl', $event);
        $leader->subcamp = 'orange';
        $member = $this->createParticipantWithRole($app->getContainer(), 'tp', $event);
        $member->subcamp = 'white';
        $repository = $this->getService($app, ParticipantRepository::class);
        $repository->persist($leader);
        $repository->persist($member);
        $this->tieToTroop($app, $member, $leader);

        self::assertSame('orange', $this->getFreshParticipant($app, $member)->getGroupSubcamp());
    }

    public function testTroopMemberWithoutLeaderHasNone(): void
    {
        $app = $this->getTestApp();
        $member = $this->createParticipantWithRole($app->getContainer(), 'tp', $this->getObrokTestEvent($app));
        $member->subcamp = 'white';
        $this->getService($app, ParticipantRepository::class)->persist($member);

        self::assertNull($this->getFreshParticipant($app, $member)->getGroupSubcamp());
    }

    public function testPatrolMemberReadsLeaderSubcamp(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $leader = $this->createParticipantWithRole($app->getContainer(), 'pl', $event);
        $leader->subcamp = 'detail.subcamp.green';
        $member = $this->createParticipantWithRole($app->getContainer(), 'pp', $event);
        $member->subcamp = 'detail.subcamp.red';
        $repository = $this->getService($app, ParticipantRepository::class);
        $repository->persist($leader);
        $repository->persist($member);
        $this->tieToPatrol($app, $member, $leader);

        self::assertSame('detail.subcamp.green', $this->getFreshParticipant($app, $member)->getGroupSubcamp());
    }

    public function testFormerTroopLeaderChangedToIstHasNone(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $this->mutateEventForTest($app->getContainer(), $event, ['allowTroops' => true, 'allowIsts' => true]);
        $leader = $this->createParticipantWithRole($app->getContainer(), 'tl', $event);
        $leader->subcamp = 'orange';
        $this->getService($app, ParticipantRepository::class)->persist($leader);

        $result = $this->getService($app, ParticipantService::class)->tryChangeRole('ist', $leader, $event);

        $fresh = $this->getFreshParticipant($app, $leader);
        self::assertSame(RoleChangeResult::Success, $result);
        self::assertSame('ist', $fresh->role?->value);
        self::assertNull($fresh->subcamp);
        self::assertNull($fresh->getGroupSubcamp());
    }
}
