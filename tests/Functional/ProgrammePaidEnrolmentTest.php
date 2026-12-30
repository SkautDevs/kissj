<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Application\DateTimeUtils;
use kissj\BankPayment\BankPaymentRepository;
use kissj\Event\Event;
use kissj\Order\ParticipantOrder;
use kissj\Participant\Admin\PaymentTransferService;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantRole;
use kissj\Participant\ParticipantService;
use kissj\Participant\Patrol\PatrolLeader;
use kissj\Participant\Patrol\PatrolParticipant;
use kissj\Participant\Patrol\PatrolService;
use kissj\Participant\TechnicalTeam\TechnicalTeamLeader;
use kissj\Participant\TechnicalTeam\TechnicalTeamParticipant;
use kissj\Participant\TechnicalTeam\TechnicalTeamService;
use kissj\Payment\Payment;
use kissj\Payment\PaymentService;
use kissj\Payment\PaymentStatus;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeEnrolment;
use kissj\Programme\ProgrammeEnrolmentRepository;
use kissj\Programme\ProgrammeEnrolmentService;
use kissj\Programme\ProgrammeRepository;
use kissj\User\UserStatus;
use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Slim\App;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\AppTestCase;

class ProgrammePaidEnrolmentTest extends AppTestCase
{
    /**
     * @param array<string, int> $prices
     */
    #[DataProvider('unconfirmedPriceProvider')]
    public function testEnrolNeedsTheCurrentPriceConfirmed(array $prices, ?int $confirmedPrice): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', $prices);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');

        $emails = $this->captureEmails($app, fn () => $this->assertRefusedWith(
            'priceNotConfirmed',
            fn () => $this->enrolmentService($app)->enrol($ist, $programme->id, $confirmedPrice),
        ));

        self::assertSame([], $emails);
        self::assertSame([], $this->enrolledProgrammeIds($app, $ist));
        self::assertSame([], $this->ordersOf($app, $event));
        self::assertSame([], $this->getFreshParticipant($app, $ist)->getPayments());
    }

    /**
     * @return array<string, array{array<string, int>, int|null}>
     */
    public static function unconfirmedPriceProvider(): array
    {
        return [
            'no price' => [['ist' => 150], null],
            'another price' => [['ist' => 150], 100],
            'zero on a priced programme' => [['ist' => 150], 0],
            'a price on a free programme' => [[], 150],
        ];
    }

    public function testConfirmedPriceMakesAWaitingOrderAndHoldsThePlace(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150], 1);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $late = $this->createPaidIstOnEvent($app, $event, 'late buyer');

        $emails = $this->captureEmails(
            $app,
            fn () => $this->enrolmentService($app)->enrol($ist, $programme->id, 150),
        );

        $orders = $this->ordersOf($app, $event);
        self::assertCount(1, $orders);
        self::assertSame('waiting', $orders[0]->getStatus()->value);
        self::assertSame('150', $orders[0]->payment->price);
        self::assertSame('Lezení', $orders[0]->payment->purpose);
        self::assertSame($ist->id, $orders[0]->participant->id);
        self::assertSame([$programme->id], $this->enrolledProgrammeIds($app, $ist));
        self::assertSame('paid', $this->getFreshParticipant($app, $ist)->getUserButNotNull()->status->value);
        self::assertCount(1, $emails);
        self::assertSame($ist->getUserButNotNull()->email, $emails[0]->getTo()[0]->getAddress());
        self::assertStringContainsString(
            $orders[0]->payment->variableSymbol,
            (string)$emails[0]->getHtmlBody(),
        );

        $this->assertRefusedWith(
            'full',
            fn () => $this->enrolmentService($app)->enrol($late, $programme->id, 150),
        );
        $this->assertRefusedWith('full', fn () => $this->enrolmentService($app)->enrol($late, $programme->id));
        self::assertCount(1, $this->ordersOf($app, $event));
    }

    public function testPatrolLeaderPaysForThePatrolInOnePayment(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['pl' => 200, 'pp' => 100]);
        $leader = $this->createPatrolLeader($app, $event, 6);

        $this->assertRefusedWith(
            'priceNotConfirmed',
            fn () => $this->enrolmentService($app)->enrol($leader, $programme->id, 200),
        );
        $this->enrolmentService($app)->enrol($leader, $programme->id, 800);

        $payments = array_values($this->getFreshParticipant($app, $leader)->getPayments());
        self::assertCount(1, $payments);
        self::assertSame('800', $payments[0]->price);
        self::assertSame('order', $payments[0]->kind->value);
        self::assertSame('paid', $this->getFreshParticipant($app, $leader)->getUserButNotNull()->status->value);
    }

    public function testFreeProgrammeMakesNoOrder(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $free = $this->createProgramme($app, $event, 'Zdarma', []);
        $freeForIst = $this->createProgramme($app, $event, 'Pro IST zdarma', ['pl' => 200], start: '+40 days');
        $ist = $this->createPaidIstOnEvent($app, $event, 'visitor');

        $emails = $this->captureEmails($app, function () use ($app, $ist, $free, $freeForIst): void {
            $this->enrolmentService($app)->enrol($ist, $free->id);
            $this->enrolmentService($app)->enrol($ist, $freeForIst->id, 0);
        });

        self::assertSame([], $emails);
        self::assertSame([$free->id, $freeForIst->id], $this->enrolledProgrammeIds($app, $ist));
        self::assertSame([], $this->ordersOf($app, $event));
    }

    public function testOpenProgrammeWithAPriceMakesAnOrderOutsideTheWindow(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->initializeMailerSettings($app, $event);
        $open = $this->createProgramme($app, $event, 'Otevřená lanovka', ['ist' => 80], null);
        $ist = $this->createPaidIstOnEvent($app, $event, 'visitor');

        $this->assertRefusedWith(
            'priceNotConfirmed',
            fn () => $this->enrolmentService($app)->enrol($ist, $open->id),
        );
        $this->enrolmentService($app)->enrol($ist, $open->id, 80);

        self::assertSame(['waiting'], $this->orderStatuses($app, $event));
        self::assertSame([$open->id], $this->enrolledProgrammeIds($app, $ist));

        $this->enrolmentService($app)->withdraw($ist, $open->id);

        self::assertSame(['cancelled'], $this->orderStatuses($app, $event));
        self::assertSame([], $this->enrolledProgrammeIds($app, $ist));
    }

    public function testWithdrawFromAWaitingOrderCancelsIt(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150]);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $this->enrolmentService($app)->enrol($ist, $programme->id, 150);

        $this->enrolmentService($app)->withdraw($ist, $programme->id);

        $orders = $this->ordersOf($app, $event);
        self::assertSame('cancelled', $orders[0]->getStatus()->value);
        self::assertSame('canceled', $orders[0]->payment->status->value);
        self::assertSame([], $this->enrolledProgrammeIds($app, $ist));
        self::assertSame('paid', $this->getFreshParticipant($app, $ist)->getUserButNotNull()->status->value);
    }

    public function testWithdrawFromAPaidProgrammeIsLocked(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150]);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $this->enrolmentService($app)->enrol($ist, $programme->id, 150);
        $this->payNewestOrder($app, $event);

        $this->assertRefusedWith(
            'paidLocked',
            fn () => $this->enrolmentService($app)->withdraw($ist, $programme->id),
        );

        $orders = $this->ordersOf($app, $event);
        self::assertSame('paid', $orders[0]->getStatus()->value);
        self::assertTrue($orders[0]->isLive());
        self::assertSame([$programme->id], $this->enrolledProgrammeIds($app, $ist));
        self::assertSame(
            'Zaplacený program nelze odhlásit, napiš organizátorům.',
            $this->translate($app, 'flash.warning.programmePaidLocked'),
        );
    }

    #[DataProvider('unresolvedBankPaymentProvider')]
    public function testMoneyThatReachedTheBankLocksTheProgramme(string $bankPaymentStatus): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150]);
        $target = $this->createProgramme($app, $event, 'Zdarma', []);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $this->enrolmentService($app)->enrol($ist, $programme->id, 150);
        $bankPaymentRepository = $this->getService($app, BankPaymentRepository::class);
        $bankPayment = $this->createBankPayment($bankPaymentRepository, $event);
        $bankPayment->variableSymbol = $this->ordersOf($app, $event)[0]->payment->variableSymbol;
        $bankPayment->status = $bankPaymentStatus;
        $bankPaymentRepository->persist($bankPayment);

        $this->assertRefusedWith(
            'paidLocked',
            fn () => $this->enrolmentService($app)->withdraw($ist, $programme->id),
        );
        $this->assertRefusedWith(
            'paidLocked',
            fn () => $this->enrolmentService($app)->swap($ist, $target->id, [$programme->id]),
        );

        self::assertSame(['waiting'], $this->orderStatuses($app, $event));
        self::assertSame([$programme->id], $this->enrolledProgrammeIds($app, $ist));

        $this->getService($app, PaymentService::class)->setBankPaymentUnrelated($bankPayment->id, $event);
        $this->enrolmentService($app)->withdraw($ist, $programme->id);

        self::assertSame(['cancelled'], $this->orderStatuses($app, $event));
        self::assertSame([], $this->enrolledProgrammeIds($app, $ist));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unresolvedBankPaymentProvider(): array
    {
        return [
            'not paired yet' => ['fresh'],
            'left unknown' => ['unknown'],
        ];
    }

    public function testAdminRemovesDespiteMoneyThatReachedTheBank(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150]);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $this->enrolmentService($app)->enrol($ist, $programme->id, 150);
        $bankPaymentRepository = $this->getService($app, BankPaymentRepository::class);
        $bankPayment = $this->createBankPayment($bankPaymentRepository, $event);
        $bankPayment->variableSymbol = $this->ordersOf($app, $event)[0]->payment->variableSymbol;
        $bankPaymentRepository->persist($bankPayment);

        $this->enrolmentService($app)->adminRemove($programme, $ist);

        self::assertSame(['cancelled'], $this->orderStatuses($app, $event));
    }

    public function testLeavingAFreeProgrammeDoesNotAskTheBank(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $first = $this->createProgramme($app, $event, 'Zdarma', []);
        $second = $this->createProgramme($app, $event, 'Taky zdarma', []);
        $ist = $this->createPaidIstOnEvent($app, $event, 'visitor');
        $this->enrolmentService($app)->enrol($ist, $first->id);
        $queries = $this->attachQueryCounter($app);

        $this->enrolmentService($app)->swap($ist, $second->id, [$first->id]);
        $this->enrolmentService($app)->withdraw($ist, $second->id);

        self::assertNotSame([], $queries->getArrayCopy());
        self::assertSame([], preg_grep('/bankpayment|bank_payment|variable_symbol/i', $queries->getArrayCopy()));
    }

    #[DataProvider('placingActionProvider')]
    public function testFailedEmailDoesNotRefuseTheEnrolment(string $action): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150]);
        $free = $this->createProgramme($app, $event, 'Zdarma', [], start: '+40 days');
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $this->enrolmentService($app)->enrol($ist, $free->id);
        $this->failSending($app, new TransportException('mail server is down'));
        $this->expectLog(Level::Error, 'Failed to send an email');

        match ($action) {
            'enrol' => $this->enrolmentService($app)->enrol($ist, $programme->id, 150),
            'swap' => $this->enrolmentService($app)->swap($ist, $programme->id, [$free->id], 150),
            default => $this->enrolmentService($app)->adminAssign($programme, $ist),
        };

        self::assertSame(['waiting'], $this->orderStatuses($app, $event));
        self::assertContains($programme->id, $this->enrolledProgrammeIds($app, $ist));
        self::assertSame(
            ['order-placed'],
            array_column($this->getLoggedContexts('Failed to send an email'), 'templateName'),
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function placingActionProvider(): array
    {
        return [
            'enrol' => ['enrol'],
            'swap' => ['swap'],
            'admin assign' => ['assign'],
        ];
    }

    public function testBrokenEmailIsThrownAfterTheEnrolmentIsSaved(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150]);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $failure = new RuntimeException('broken template');
        $this->failSending($app, $failure);

        $thrown = null;
        try {
            $this->enrolmentService($app)->enrol($ist, $programme->id, 150);
        } catch (RuntimeException $e) {
            $thrown = $e;
        }

        self::assertSame($failure, $thrown);
        self::assertSame(['waiting'], $this->orderStatuses($app, $event));
        self::assertSame([$programme->id], $this->enrolledProgrammeIds($app, $ist));
    }

    public function testWithdrawWorksAfterAnAdminCancelledThePayment(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150]);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $this->enrolmentService($app)->enrol($ist, $programme->id, 150);

        $this->getService($app, ParticipantService::class)
            ->cancelPayment($this->ordersOf($app, $event)[0]->payment, 'reason');

        self::assertSame(['waived'], $this->orderStatuses($app, $event));
        self::assertSame([$programme->id], $this->enrolledProgrammeIds($app, $ist));

        $this->enrolmentService($app)->withdraw($ist, $programme->id);

        self::assertSame(['cancelled'], $this->orderStatuses($app, $event));
        self::assertSame([], $this->enrolledProgrammeIds($app, $ist));
    }

    public function testSwapReplacesAWaitingOrder(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $old = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150]);
        $new = $this->createProgramme($app, $event, 'Lanovka', ['ist' => 90]);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $this->enrolmentService($app)->enrol($ist, $old->id, 150);

        $emails = $this->captureEmails(
            $app,
            fn () => $this->enrolmentService($app)->swap($ist, $new->id, [$old->id], 90),
        );

        self::assertCount(1, $emails);
        self::assertStringContainsString('Lanovka', (string)$emails[0]->getHtmlBody());
        self::assertSame(['waiting', 'cancelled'], $this->orderStatuses($app, $event));
        self::assertSame('90', $this->ordersOf($app, $event)[0]->payment->price);
        self::assertSame([$new->id], $this->enrolledProgrammeIds($app, $ist));
    }

    public function testSwapFromAWaitingOrderIntoAFreeProgrammeCancelsThePayment(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $old = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150]);
        $free = $this->createProgramme($app, $event, 'Zdarma', []);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $this->enrolmentService($app)->enrol($ist, $old->id, 150);

        $emails = $this->captureEmails(
            $app,
            fn () => $this->enrolmentService($app)->swap($ist, $free->id, [$old->id]),
        );

        self::assertSame([], $emails);
        self::assertSame(['cancelled'], $this->orderStatuses($app, $event));
        self::assertSame('canceled', $this->ordersOf($app, $event)[0]->payment->status->value);
        self::assertSame([$free->id], $this->enrolledProgrammeIds($app, $ist));
    }

    public function testSwapOutOfAPaidProgrammeIsRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $waiting = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150]);
        $paid = $this->createProgramme($app, $event, 'Lanovka', ['ist' => 90], start: '+31 days');
        $target = $this->createProgramme($app, $event, 'Zdarma', []);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $this->enrolmentService($app)->enrol($ist, $waiting->id, 150);
        $this->enrolmentService($app)->enrol($ist, $paid->id, 90);
        $this->payNewestOrder($app, $event);

        $this->assertRefusedWith(
            'paidLocked',
            fn () => $this->enrolmentService($app)->swap($ist, $target->id, [$waiting->id, $paid->id]),
        );

        self::assertSame(['paid', 'waiting'], $this->orderStatuses($app, $event));
        self::assertSame([$waiting->id, $paid->id], $this->enrolledProgrammeIds($app, $ist));
    }

    public function testSwapWithoutTheRightPriceKeepsTheOldOrder(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $old = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150]);
        $new = $this->createProgramme($app, $event, 'Lanovka', ['ist' => 90]);
        $full = $this->createProgramme($app, $event, 'Plný program', ['ist' => 90], 0);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $this->enrolmentService($app)->enrol($ist, $old->id, 150);

        $this->assertRefusedWith(
            'priceNotConfirmed',
            fn () => $this->enrolmentService($app)->swap($ist, $new->id, [$old->id]),
        );
        $this->assertRefusedWith(
            'priceNotConfirmed',
            fn () => $this->enrolmentService($app)->swap($ist, $new->id, [$old->id], 150),
        );
        $this->assertRefusedWith(
            'full',
            fn () => $this->enrolmentService($app)->swap($ist, $full->id, [$old->id]),
        );

        self::assertSame(['waiting'], $this->orderStatuses($app, $event));
        self::assertSame([$old->id], $this->enrolledProgrammeIds($app, $ist));
    }

    public function testAdminAssignMakesAnOrder(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150]);
        $ist = $this->createPaidIstOnEvent($app, $event, 'assigned');

        $emails = $this->captureEmails(
            $app,
            fn () => $this->enrolmentService($app)->adminAssign($programme, $ist),
        );

        $orders = $this->ordersOf($app, $event);
        self::assertCount(1, $orders);
        self::assertSame('waiting', $orders[0]->getStatus()->value);
        self::assertSame('150', $orders[0]->payment->price);
        self::assertSame([$programme->id], $this->enrolledProgrammeIds($app, $ist));
        self::assertCount(1, $emails);
        self::assertSame($ist->getUserButNotNull()->email, $emails[0]->getTo()[0]->getAddress());
        self::assertStringNotContainsString('Platíš za člena', (string)$emails[0]->getHtmlBody());
    }

    public function testAdminAssignToAFreeProgrammeMakesNoOrder(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Pro IST zdarma', ['pl' => 200]);
        $ist = $this->createPaidIstOnEvent($app, $event, 'assigned');

        $emails = $this->captureEmails(
            $app,
            fn () => $this->enrolmentService($app)->adminAssign($programme, $ist),
        );

        self::assertSame([], $emails);
        self::assertSame([], $this->ordersOf($app, $event));
        self::assertSame([$programme->id], $this->enrolledProgrammeIds($app, $ist));
    }

    public function testAdminAssignOfAPatrolMemberBillsTheLeader(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['pl' => 200, 'pp' => 100]);
        $member = $this->createPatrolMemberOnEvent($app, $event, 'Bobek');
        $leader = $member->patrolLeader;

        $emails = $this->captureEmails(
            $app,
            fn () => $this->enrolmentService($app)->adminAssign($programme, $member),
        );

        $orders = $this->ordersOf($app, $event);
        self::assertCount(1, $orders);
        self::assertSame($leader->id, $orders[0]->participant->id);
        self::assertSame('100', $orders[0]->payment->price);
        self::assertSame([$programme->id], $this->enrolledProgrammeIds($app, $member));
        self::assertSame([], $this->enrolledProgrammeIds($app, $leader));
        self::assertCount(1, $emails);
        self::assertSame($leader->getUserButNotNull()->email, $emails[0]->getTo()[0]->getAddress());
        self::assertStringContainsString(
            'Platíš za člena: Member Of Patrol - Bobek.',
            (string)$emails[0]->getHtmlBody(),
        );
    }

    public function testAdminRemoveReleasesTheOrder(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150]);
        $payer = $this->createPaidIstOnEvent($app, $event, 'payer');
        $debtor = $this->createPaidIstOnEvent($app, $event, 'debtor');
        $this->enrolmentService($app)->enrol($payer, $programme->id, 150);
        $this->payNewestOrder($app, $event);
        $this->enrolmentService($app)->enrol($debtor, $programme->id, 150);

        $this->enrolmentService($app)->adminRemove($programme, $payer);
        $this->enrolmentService($app)->adminRemove($programme, $debtor);

        self::assertSame(['cancelled', 'toRefund'], $this->orderStatuses($app, $event));
        self::assertSame([], $this->enrolledProgrammeIds($app, $payer));
        self::assertSame([], $this->enrolledProgrammeIds($app, $debtor));
    }

    public function testCancelledRegistrationReleasesEveryOrder(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $paid = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150]);
        $waiting = $this->createProgramme($app, $event, 'Lanovka', ['ist' => 90], start: '+31 days');
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $this->enrolmentService($app)->enrol($ist, $paid->id, 150);
        $this->payNewestOrder($app, $event);
        $this->enrolmentService($app)->enrol($ist, $waiting->id, 90);

        $this->getService($app, ParticipantService::class)->cancelParticipant($ist);

        self::assertSame(['cancelled', 'toRefund'], $this->orderStatuses($app, $event));
        self::assertSame([], $this->enrolledProgrammeIds($app, $ist));
        self::assertSame('cancelled', $this->getFreshParticipant($app, $ist)->getUserButNotNull()->status->value);
    }

    public function testTicketTransferMovesThePaidProgrammeOfATroopParticipant(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['tp' => 150]);
        $leader = $this->createParticipantWithStatus($app, 'tl', $event, UserStatus::Paid);
        $giver = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Paid);
        $this->tieToTroop($app, $giver, $leader);
        $this->createFinancesPayment($app, $event, PaymentStatus::Paid, '500', participant: $giver);
        $this->enrolmentService($app)->enrol($giver, $programme->id, 150);
        $this->payNewestOrder($app, $event);
        $recipient = $this->createParticipantWithStatus($app, 'tp', $event, UserStatus::Approved);

        $this->transferTicket($app, $giver, $recipient);

        self::assertSame([], $this->enrolledProgrammeIds($app, $giver));
        self::assertSame([$programme->id], $this->enrolledProgrammeIds($app, $recipient));
        $order = $this->ordersOf($app, $event)[0];
        self::assertSame('paid', $order->getStatus()->value);
        self::assertSame($recipient->id, $order->participant->id);
        self::assertSame($recipient->id, $order->payment->participant->id);
    }

    public function testTicketTransferMovesThePaidProgrammeAndFreesTheRest(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $enrolmentRepository = $this->getService($app, ProgrammeEnrolmentRepository::class);
        $paid = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150]);
        $waiting = $this->createProgramme($app, $event, 'Lanovka', ['ist' => 90], start: '+31 days');
        $free = $this->createProgramme($app, $event, 'Zdarma', [], start: '+32 days');
        $waived = $this->createProgramme($app, $event, 'Prominutý', ['ist' => 70], start: '+33 days');
        $giver = $this->createPaidIstOnEvent($app, $event, 'giver');
        $registrationPayment = $this->createFinancesPayment(
            $app,
            $event,
            PaymentStatus::Paid,
            '500',
            participant: $giver,
        );
        $recipient = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $this->enrolmentService($app)->enrol($giver, $paid->id, 150);
        $this->payNewestOrder($app, $event);
        $this->enrolmentService($app)->enrol($giver, $waived->id, 70);
        $this->getService($app, ParticipantService::class)
            ->cancelPayment($this->ordersOf($app, $event)[0]->payment, 'reason');
        $this->enrolmentService($app)->enrol($giver, $waiting->id, 90);
        $this->enrolmentService($app)->enrol($giver, $free->id);
        self::assertSame(['waiting', 'waived', 'paid'], $this->orderStatuses($app, $event));
        self::assertSame([1, 1, 1, 1], $this->takenSeats($app, $paid, $waiting, $free, $waived));
        $giverEnrolment = $enrolmentRepository->findActive($paid, $giver);
        self::assertNotNull($giverEnrolment);
        $paid->prices = ['ist' => 999];
        $this->getService($app, ProgrammeRepository::class)->persist($paid);

        $emails = $this->captureEmails($app, fn () => $this->transferTicket($app, $giver, $recipient));

        self::assertSame(
            [
                $event->readableName . ' - Objednávka zrušena',
                $event->readableName . ' - Objednávka zrušena',
                $event->readableName . ' - ' . $this->translate($app, 'email.payment-transfered-to-you.subject'),
                $event->readableName . ' - ' . $this->translate($app, 'email.payment-transfered-from-you.subject'),
            ],
            array_map(static fn (TemplatedEmail $email): ?string => $email->getSubject(), $emails),
        );
        self::assertNotNull($this->fetchDeletedAt($app, 'programme_enrolment', $giverEnrolment->id));
        self::assertSame(
            [$recipient->id],
            array_map(
                static fn (ProgrammeEnrolment $enrolment): int => $enrolment->participant->id,
                $enrolmentRepository->findActiveForProgramme($paid),
            ),
        );
        self::assertSame([$paid->id], $this->enrolledProgrammeIds($app, $recipient));
        self::assertSame([], $this->enrolledProgrammeIds($app, $giver));
        self::assertSame([1, 0, 0, 0], $this->takenSeats($app, $paid, $waiting, $free, $waived));
        self::assertSame(
            [['participantId' => $giver->id, 'enrolmentCount' => 3]],
            $this->getLoggedContexts('Freed programme enrolments of participant'),
        );
        self::assertSame(['cancelled', 'cancelled', 'paid'], $this->orderStatuses($app, $event));
        self::assertSame([$giver->id, $giver->id, $recipient->id], $this->orderPayerIds($app, $event));
        $orders = $this->ordersOf($app, $event);
        self::assertSame('canceled', $orders[0]->payment->status->value);
        self::assertSame('canceled', $orders[1]->payment->status->value);
        self::assertSame('paid', $orders[2]->payment->status->value);
        self::assertSame('150', $orders[2]->payment->price);
        self::assertSame(150, array_values($orders[2]->lines)[0]->payerPrice);
        self::assertSame(
            [$orders[1]->payment->id, $orders[0]->payment->id],
            $this->paymentIdsOf($app, $giver),
        );
        self::assertSame(
            [$registrationPayment->id, $orders[2]->payment->id],
            $this->paymentIdsOf($app, $recipient),
        );
    }

    public function testTicketTransferRefundsAProgrammeTheRecipientAlreadyHas(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150]);
        $giver = $this->createPaidIstOnEvent($app, $event, 'giver');
        $this->createFinancesPayment($app, $event, PaymentStatus::Paid, '500', participant: $giver);
        $recipient = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $this->enrolmentService($app)->enrol($giver, $programme->id, 150);
        $this->payNewestOrder($app, $event);
        $this->enrolmentService($app)->adminAssign($programme, $recipient);

        $this->transferTicket($app, $giver, $recipient);

        self::assertSame(['waiting', 'toRefund'], $this->orderStatuses($app, $event));
        self::assertSame([$recipient->id, $giver->id], $this->orderPayerIds($app, $event));
        self::assertSame([$programme->id], $this->enrolledProgrammeIds($app, $recipient));
        self::assertSame([], $this->enrolledProgrammeIds($app, $giver));
        self::assertSame([1], $this->takenSeats($app, $programme));
    }

    public function testRecipientOfATicketCannotWithdrawFromTheMovedProgramme(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení', ['ist' => 150]);
        $giver = $this->createPaidIstOnEvent($app, $event, 'giver');
        $this->createFinancesPayment($app, $event, PaymentStatus::Paid, '500', participant: $giver);
        $recipient = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $this->enrolmentService($app)->enrol($giver, $programme->id, 150);
        $this->payNewestOrder($app, $event);

        $this->transferTicket($app, $giver, $recipient);

        $this->assertRefusedWith(
            'paidLocked',
            fn () => $this->enrolmentService($app)->withdraw(
                $this->getFreshParticipant($app, $recipient),
                $programme->id,
            ),
        );
        self::assertSame([$programme->id], $this->enrolledProgrammeIds($app, $recipient));
    }

    public function testDeletingPatrolMemberSettlesOrders(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $member = $this->createPatrolMemberOnEvent($app, $event, 'Bobek');
        $this->assignPaidAndWaitingProgramme($app, $event, $member);
        $memberId = $member->id;

        $this->getService($app, PatrolService::class)->deletePatrolParticipant($member);

        $this->assertPaidAndNewerWaitingOrderSettled($app, $event);
        self::assertFalse($this->getService($app, ParticipantRepository::class)->isExisting(['id' => $memberId]));
    }

    public function testDeletingTechnicalTeamMemberSettlesOrders(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $leader = $this->getFreshParticipant(
            $app,
            $this->createParticipantWithStatus($app, 'ttl', $event, UserStatus::Paid),
        );
        self::assertInstanceOf(TechnicalTeamLeader::class, $leader);
        $member = new TechnicalTeamParticipant();
        $member->technicalTeamLeader = $leader;
        $this->getService($app, ParticipantRepository::class)->persist($member);
        $this->assignPaidAndWaitingProgramme($app, $event, $member);
        $memberId = $member->id;

        $this->getService($app, TechnicalTeamService::class)->deleteTechnicalTeamParticipant($member);

        $this->assertPaidAndNewerWaitingOrderSettled($app, $event);
        self::assertFalse($this->getService($app, ParticipantRepository::class)->isExisting(['id' => $memberId]));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function prepareEvent(App $app): Event
    {
        $slug = $this->getNavigamusTestEvent($app)->slug;
        $this->openProgrammeEnrolmentWindow($app, $slug);
        $event = $this->getNavigamusTestEvent($app);
        $this->initializeMailerSettings($app, $event);

        return $event;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function enrolmentService(App $app): ProgrammeEnrolmentService
    {
        return $this->getService($app, ProgrammeEnrolmentService::class);
    }

    /**
     * @param App<ContainerInterface> $app
     * @return list<string> newest first
     */
    private function orderStatuses(App $app, Event $event): array
    {
        return array_map(
            static fn (ParticipantOrder $order): string => $order->getStatus()->value,
            $this->ordersOf($app, $event),
        );
    }

    /**
     * @param App<ContainerInterface> $app
     * @return list<int>
     */
    private function enrolledProgrammeIds(App $app, Participant $participant): array
    {
        return array_map(
            static fn (Programme $programme): int => $programme->id,
            $this->getService($app, ProgrammeRepository::class)->findActiveForParticipant($participant),
        );
    }

    /**
     * @param App<ContainerInterface> $app
     * @return list<int> newest first
     */
    private function orderPayerIds(App $app, Event $event): array
    {
        return array_map(
            static fn (ParticipantOrder $order): int => $order->participant->id,
            $this->ordersOf($app, $event),
        );
    }

    /**
     * @param App<ContainerInterface> $app
     * @return list<int>
     */
    private function paymentIdsOf(App $app, Participant $participant): array
    {
        $ids = array_map(
            static fn (Payment $payment): int => $payment->id,
            array_values($this->getFreshParticipant($app, $participant)->getPayments()),
        );
        sort($ids);

        return $ids;
    }

    /**
     * @param App<ContainerInterface> $app
     * @return list<int>
     */
    private function takenSeats(App $app, Programme ...$programmes): array
    {
        return array_map(
            $this->getService($app, ProgrammeEnrolmentRepository::class)->countActiveForProgramme(...),
            array_values($programmes),
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function transferTicket(App $app, Participant $giver, Participant $recipient): void
    {
        $this->getService($app, PaymentTransferService::class)->transferPayment(
            $this->getFreshParticipant($app, $giver),
            $this->getFreshParticipant($app, $recipient),
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function assignPaidAndWaitingProgramme(App $app, Event $event, Participant $member): void
    {
        $prices = ['pp' => 100, 'ttp' => 100];
        $paid = $this->createProgramme($app, $event, 'Lezení', $prices);
        $waiting = $this->createProgramme($app, $event, 'Lanovka', $prices, start: '+31 days');
        $this->enrolmentService($app)->adminAssign($paid, $member);
        $this->payNewestOrder($app, $event);
        $this->enrolmentService($app)->adminAssign($waiting, $member);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createPatrolLeader(App $app, Event $event, int $memberCount): Participant
    {
        $leader = $this->getFreshParticipant(
            $app,
            $this->createParticipantWithStatus($app, 'pl', $event, UserStatus::Paid),
        );
        self::assertInstanceOf(PatrolLeader::class, $leader);
        for ($i = 0; $i < $memberCount; $i++) {
            $member = new PatrolParticipant();
            $member->patrolLeader = $leader;
            $this->getService($app, ParticipantRepository::class)->persist($member);
        }

        return $this->getFreshParticipant($app, $leader);
    }

    /**
     * @param App<ContainerInterface> $app
     * @param array<string, int> $prices
     */
    private function createProgramme(
        App $app,
        Event $event,
        string $name,
        array $prices,
        ?int $capacity = 10,
        string $start = '+30 days',
    ): Programme {
        $programme = new Programme();
        $programme->name = $name;
        $programme->description = 'description';
        $programme->start = DateTimeUtils::getDateTime($start);
        $programme->end = DateTimeUtils::getDateTime($start)->modify('+2 hours');
        $programme->capacity = $capacity;
        $programme->isAutoenrolled = false;
        $programme->event = $event;
        $programme->section = $this->createProgrammeSection($app->getContainer(), $event);
        $programme->subcamps = [];
        $programme->roles = ParticipantRole::all();
        $programme->prices = $prices;
        $this->getService($app, ProgrammeRepository::class)->persist($programme);

        return $programme;
    }
}
