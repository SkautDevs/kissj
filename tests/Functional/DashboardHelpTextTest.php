<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Application\DateTimeUtils;
use kissj\Participant\Participant;
use kissj\Payment\PaymentStatus;
use kissj\User\UserStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class DashboardHelpTextTest extends AppTestCase
{
    #[DataProvider('provideOpenHelp')]
    public function testOpenHelpFollowsTheRole(string $role, string $key): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $participant = $this->createParticipantWithStatus($app, $role, $event, UserStatus::Open);

        $header = $this->headerOf($participant);

        self::assertStringContainsString($this->translate($app, 'userCustomHelp.' . $key), $header);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideOpenHelp(): iterable
    {
        yield 'ist' => ['ist', 'statusOpen'];
        yield 'guest' => ['guest', 'statusOpen'];
        yield 'patrol leader' => ['pl', 'statusOpenPl'];
        yield 'troop leader' => ['tl', 'statusOpenTl'];
        yield 'troop participant' => ['tp', 'statusOpenTp'];
        yield 'technical team leader' => ['ttl', 'statusOpenTtl'];
    }

    public function testOpenTroopParticipantInATroopGetsThePlainOpenHelp(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $leader = $this->createParticipantWithRole($app->getContainer(), 'tl', $event);
        $member = $this->createParticipantWithRole($app->getContainer(), 'tp', $event);
        $this->tieToTroop($app, $member, $leader);

        $header = $this->headerOf($member);

        self::assertStringContainsString($this->translate($app, 'userCustomHelp.statusOpen'), $header);
        self::assertStringNotContainsString($this->translate($app, 'userCustomHelp.statusOpenTp'), $header);
    }

    #[DataProvider('provideClosedHelp')]
    public function testClosedHelpIsFollowedByTheContactLink(string $role, string $key): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $participant = $this->createParticipantWithStatus($app, $role, $event, UserStatus::Closed);

        $header = $this->headerOf($participant);

        self::assertStringContainsString($this->translate($app, 'userCustomHelp.' . $key), $header);
        self::assertStringContainsString('href="mailto:' . $event->contactEmail . '"', $header);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideClosedHelp(): iterable
    {
        yield 'ist' => ['ist', 'statusClosed'];
        yield 'guest' => ['guest', 'statusClosedGuest'];
        yield 'technical team leader' => ['ttl', 'statusClosedTtl'];
        yield 'troop participant' => ['tp', 'statusClosedTp'];
    }

    #[DataProvider('provideApprovedHelp')]
    public function testApprovedHelpNamesTheNextStep(string $role, string $key): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $participant = $this->createParticipantWithStatus($app, $role, $event, UserStatus::Approved);

        self::assertStringContainsString(
            $this->translate($app, 'userCustomHelp.' . $key),
            $this->headerOf($participant),
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideApprovedHelp(): iterable
    {
        yield 'ist' => ['ist', 'statusApproved'];
        yield 'troop participant' => ['tp', 'statusApprovedTp'];
    }

    public function testEventOverrideOfApprovedHelpStillWins(): void
    {
        $app = $this->getTestApp();
        $event = $this->getObrokTestEvent($app);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);

        $header = $this->headerOf($ist);

        self::assertStringContainsString('zaplatit registrační poplatek za skupinu.', $header);
        self::assertStringNotContainsString($this->translate($app, 'userCustomHelp.statusApproved'), $header);
    }

    public function testPaidIstWithMissingTrainingIsSentToTheTraining(): void
    {
        $app = $this->getTestApp();
        $ist = $this->createPaidNavigamusParticipant($app, 'ist');

        $header = $this->headerOf($ist);

        self::assertStringContainsString($this->translate($app, 'userCustomHelp.statusPaid'), $header);
        self::assertStringContainsString($this->translate($app, 'userCustomHelp.nextTraining'), $header);
        self::assertStringNotContainsString($this->nextNothing($app, $ist), $header);
        self::assertStringContainsString('trénink Bezpečný skauting', $header);
    }

    public function testPaidIstWithDoneTrainingHasNothingLeftToDo(): void
    {
        $app = $this->getTestApp();
        $ist = $this->createPaidNavigamusParticipant($app, 'ist');
        $this->finishTraining($app, $ist);

        $header = $this->headerOf($ist);

        self::assertStringContainsString($this->translate($app, 'userCustomHelp.statusPaid'), $header);
        self::assertStringContainsString($this->nextNothing($app, $ist), $header);
        self::assertStringNotContainsString($this->translate($app, 'userCustomHelp.nextTraining'), $header);
        self::assertStringContainsString($ist->getUserButNotNull()->event->readableName, $header);
    }

    public function testPaidGuestHasNoTraining(): void
    {
        $app = $this->getTestApp();
        $guest = $this->createPaidNavigamusParticipant($app, 'guest');

        $header = $this->headerOf($guest);

        self::assertStringContainsString($this->translate($app, 'userCustomHelp.statusPaidGuest'), $header);
        self::assertStringContainsString($this->nextNothing($app, $guest), $header);
        self::assertStringNotContainsString($this->translate($app, 'userCustomHelp.nextTraining'), $header);
    }

    public function testPaidTechnicalTeamLeaderFollowsTheOwnTraining(): void
    {
        $app = $this->getTestApp();
        $leader = $this->createPaidNavigamusParticipant($app, 'ttl');

        $missing = $this->headerOf($leader);

        self::assertStringContainsString($this->translate($app, 'userCustomHelp.statusPaidTtl'), $missing);
        self::assertStringContainsString($this->translate($app, 'userCustomHelp.nextTraining'), $missing);
        self::assertStringNotContainsString($this->nextNothing($app, $leader), $missing);

        $this->finishTraining($app, $leader);

        $done = $this->headerOf($leader);

        self::assertStringContainsString($this->translate($app, 'userCustomHelp.statusPaidTtl'), $done);
        self::assertStringContainsString($this->nextNothing($app, $leader), $done);
        self::assertStringNotContainsString($this->translate($app, 'userCustomHelp.nextTraining'), $done);
    }

    public function testCancelledHelpIsFollowedByTheContactLink(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Cancelled);

        $header = $this->headerOf($ist);

        self::assertStringContainsString($this->translate($app, 'userCustomHelp.statusCancelled'), $header);
        self::assertStringContainsString('href="mailto:' . $event->contactEmail . '"', $header);
    }

    public function testHeaderHoldsNoPaymentList(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $payment = $this->createFinancesPayment($app, $event, PaymentStatus::Waiting, '100', participant: $ist);

        $body = $this->renderDashboardBody($ist);

        self::assertStringContainsString($payment->variableSymbol, $body);
        self::assertStringNotContainsString($payment->variableSymbol, $this->cardBody($body, 'dashboardHeader'));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createPaidNavigamusParticipant(App $app, string $role): Participant
    {
        $event = $this->getNavigamusTestEvent($app);
        $this->mutateEventForTest($app->getContainer(), $event, ['endDay' => DateTimeUtils::getDateTime('+10 days')]);

        return $this->createParticipantWithStatus($app, $role, $event, UserStatus::Paid);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function nextNothing(App $app, Participant $participant): string
    {
        return $this->translate($app, 'userCustomHelp.nextNothing', [
            '%event.getReadableName%' => $participant->getUserButNotNull()->event->readableName,
        ]);
    }

    private function headerOf(Participant $participant): string
    {
        return $this->cardBody($this->renderDashboardBody($participant), 'dashboardHeader');
    }
}
