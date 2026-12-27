<?php

declare(strict_types=1);

namespace Tests\Functional;

use DateTimeImmutable;
use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Order\ParticipantOrder;
use kissj\Participant\Admin\PaymentTransferService;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRole;
use kissj\Participant\ParticipantService;
use kissj\Participant\Patrol\PatrolService;
use kissj\Payment\PaymentStatus;
use kissj\Programme\Import\ProgrammeImportService;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeData;
use kissj\Programme\ProgrammeEnrolmentService;
use kissj\Programme\ProgrammeRepository;
use kissj\Programme\ProgrammeService;
use kissj\User\UserRepository;
use kissj\User\UserStatus;
use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Slim\App;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mailer\Event\MessageEvent;
use Tests\AppTestCase;

class OrderReleasedEmailTest extends AppTestCase
{
    private const string DONT_PAY = 'Platba je zrušená, už ji neplať!';
    private const string MONEY_RETURNED = 'Zaplacené peníze ti vrátíme.';

    /**
     * @param list<string> $expectedMoneySentences
     */
    #[DataProvider('orderStateProvider')]
    public function testAdminRemoveTellsThePayer(string $state, array $expectedMoneySentences): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení');
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $this->assignInState($app, $event, $programme, $ist, $state);

        $emails = $this->captureEmails($app, fn () => $this->enrolmentService($app)->adminRemove($programme, $ist));

        self::assertSame([$ist->getUserButNotNull()->email], $this->recipientsOf($emails));
        self::assertSame($event->readableName . ' - Objednávka zrušena', $emails[0]->getSubject());
        $body = $this->bodyOf($emails[0]);
        self::assertStringContainsString('Admin tě odebral z programu Lezení.', $body);
        self::assertSame($expectedMoneySentences, $this->moneySentencesIn($body));
        self::assertStringNotContainsString('za člena', $body);
    }

    /**
     * @return array<string, array{string, list<string>}>
     */
    public static function orderStateProvider(): array
    {
        return [
            'waiting' => ['waiting', [self::DONT_PAY]],
            'paid' => ['paid', [self::MONEY_RETURNED]],
            'waived' => ['waived', []],
        ];
    }

    public function testAdminRemoveOfAMemberTellsTheLeaderWhoItWas(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení');
        $member = $this->createPatrolMemberOnEvent($app, $event, 'Bobek');
        $this->assignInState($app, $event, $programme, $member, 'waiting');

        $emails = $this->captureEmails(
            $app,
            fn () => $this->enrolmentService($app)->adminRemove($programme, $member),
        );

        self::assertSame([$member->patrolLeader->getUserButNotNull()->email], $this->recipientsOf($emails));
        $body = $this->bodyOf($emails[0]);
        self::assertStringContainsString('Admin odebral člena z programu Lezení.', $body);
        self::assertStringContainsString('Objednávka byla za člena: Member Of Patrol - Bobek.', $body);
        self::assertStringNotContainsString('Admin tě odebral', $body);
        self::assertSame([self::DONT_PAY], $this->moneySentencesIn($body));
    }

    public function testDeletedProgrammeTellsEveryPayer(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení');
        $paid = $this->createPaidIstOnEvent($app, $event, 'paid');
        $this->assignInState($app, $event, $programme, $paid, 'paid');
        $member = $this->createPatrolMemberOnEvent($app, $event, 'Bobek');
        $this->assignInState($app, $event, $programme, $member, 'waiting');
        $free = $this->createParticipantWithStatus($app, 'guest', $event, UserStatus::Paid);
        $this->enrolmentService($app)->adminAssign($programme, $free);

        $emails = $this->captureEmails(
            $app,
            fn () => $this->getService($app, ProgrammeService::class)->deleteProgramme($programme),
        );

        self::assertSame(
            [$paid->getUserButNotNull()->email, $member->patrolLeader->getUserButNotNull()->email],
            $this->recipientsOf($emails),
        );
        $paidBody = $this->bodyOf($emails[0]);
        self::assertStringContainsString('Program Lezení byl zrušen.', $paidBody);
        self::assertSame([self::MONEY_RETURNED], $this->moneySentencesIn($paidBody));
        self::assertStringNotContainsString('za člena', $paidBody);
        $waitingBody = $this->bodyOf($emails[1]);
        self::assertStringContainsString('Program Lezení byl zrušen.', $waitingBody);
        self::assertStringContainsString('Objednávka byla za člena: Member Of Patrol - Bobek.', $waitingBody);
        self::assertSame([self::DONT_PAY], $this->moneySentencesIn($waitingBody));
    }

    public function testSwitchToAutoenrolledTellsThePayers(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení');
        $waiting = $this->createPaidIstOnEvent($app, $event, 'waiting');
        $this->assignInState($app, $event, $programme, $waiting, 'waiting');
        $paid = $this->createPaidIstOnEvent($app, $event, 'paid');
        $this->assignInState($app, $event, $programme, $paid, 'paid');

        $emails = $this->captureEmails(
            $app,
            fn () => $this->getService($app, ProgrammeService::class)->updateProgramme(
                $programme,
                new ProgrammeData(
                    'Lezení',
                    'description',
                    DateTimeImmutable::createFromInterface($programme->start),
                    DateTimeImmutable::createFromInterface($programme->end),
                    10,
                    true,
                    $programme->roles,
                    [],
                    $programme->section,
                    null,
                    [],
                ),
            ),
        );

        $this->assertToldAboutTheSwitch($emails, $waiting, $paid);
    }

    public function testImportThatSwitchesToAutoenrolledTellsThePayers(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení');
        $waiting = $this->createPaidIstOnEvent($app, $event, 'waiting');
        $this->assignInState($app, $event, $programme, $waiting, 'waiting');
        $paid = $this->createPaidIstOnEvent($app, $event, 'paid');
        $this->assignInState($app, $event, $programme, $paid, 'paid');
        $header = "id\tname\tdescription\tsection\tplace\tstart\tend\tcapacity\tisAutoenrolled\troles\tsubcamps";
        $row = implode("\t", [
            $programme->id, 'Lezení', 'description', $programme->section->name, '',
            '2099-06-05 10:00', '2099-06-05 12:00', '10', '1', 'ist', '',
        ]);

        $emails = $this->captureEmails(
            $app,
            fn () => $this->getService($app, ProgrammeImportService::class)
                ->apply($event, $header . "\n" . $row, $this->createAdminUser($app)),
        );

        $this->assertToldAboutTheSwitch($emails, $waiting, $paid);
    }

    public function testTicketTransferTellsTheGiverAboutOrdersThatDoNotMove(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $giver = $this->createPaidIstOnEvent($app, $event, 'giver');
        $this->createFinancesPayment($app, $event, PaymentStatus::Paid, '500', participant: $giver);
        $recipient = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $this->assignInState($app, $event, $this->createProgramme($app, $event, 'Lezení'), $giver, 'paid');
        $this->assignInState($app, $event, $this->createProgramme($app, $event, 'Lanovka'), $giver, 'waiting');
        $this->assignInState($app, $event, $this->createProgramme($app, $event, 'Rafty'), $giver, 'waived');

        $emails = $this->orderEmailsIn($this->captureEmails(
            $app,
            fn () => $this->getService($app, PaymentTransferService::class)->transferPayment(
                $this->getFreshParticipant($app, $giver),
                $this->getFreshParticipant($app, $recipient),
            ),
        ));

        $giverEmail = $giver->getUserButNotNull()->email;
        self::assertSame([$giverEmail, $giverEmail], $this->recipientsOf($emails));
        $waitingBody = $this->bodyOf($emails[0]);
        self::assertStringContainsString('Tvůj lístek byl převeden na jiného účastníka.', $waitingBody);
        self::assertStringContainsString('Lanovka', $waitingBody);
        self::assertSame([self::DONT_PAY], $this->moneySentencesIn($waitingBody));
        $waivedBody = $this->bodyOf($emails[1]);
        self::assertStringContainsString('Tvůj lístek byl převeden na jiného účastníka.', $waivedBody);
        self::assertStringContainsString('Rafty', $waivedBody);
        self::assertSame([], $this->moneySentencesIn($waivedBody));
    }

    public function testCancelledRegistrationTellsThePerson(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $this->assignInState($app, $event, $this->createProgramme($app, $event, 'Lezení'), $ist, 'paid');
        $this->assignInState($app, $event, $this->createProgramme($app, $event, 'Lanovka'), $ist, 'waiting');

        $emails = $this->captureEmails(
            $app,
            fn () => $this->getService($app, ParticipantService::class)->cancelParticipant($ist),
        );

        $email = $ist->getUserButNotNull()->email;
        self::assertSame([$email, $email], $this->recipientsOf($emails));
        $paidBody = $this->bodyOf($emails[0]);
        self::assertStringContainsString('Tvoje registrace byla zrušena.', $paidBody);
        self::assertStringContainsString('Lezení', $paidBody);
        self::assertSame([self::MONEY_RETURNED], $this->moneySentencesIn($paidBody));
        $waitingBody = $this->bodyOf($emails[1]);
        self::assertStringContainsString('Tvoje registrace byla zrušena.', $waitingBody);
        self::assertStringContainsString('Lanovka', $waitingBody);
        self::assertSame([self::DONT_PAY], $this->moneySentencesIn($waitingBody));
    }

    public function testChangeThePayerMadeThemselfSendsNoEmail(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $first = $this->createProgramme($app, $event, 'Lezení');
        $second = $this->createProgramme($app, $event, 'Lanovka');
        $free = $this->createProgramme($app, $event, 'Zdarma', []);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $this->assignInState($app, $event, $first, $ist, 'waiting');
        $this->assignInState($app, $event, $second, $ist, 'waiting');
        $member = $this->createPatrolMemberOnEvent($app, $event, 'Bobek');
        $this->assignInState($app, $event, $first, $member, 'waiting');

        $emails = $this->captureEmails($app, function () use ($app, $ist, $member, $first, $second, $free): void {
            $this->enrolmentService($app)->withdraw($ist, $first->id);
            $this->enrolmentService($app)->swap($ist, $free->id, [$second->id]);
            $this->getService($app, PatrolService::class)->deletePatrolParticipant($member);
        });

        self::assertSame([], $emails);
        self::assertSame(['cancelled', 'cancelled', 'cancelled'], $this->orderStatuses($app, $event));
    }

    public function testDeletedProgrammeLooksItsOrdersUpOnce(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení');
        for ($i = 0; $i < 3; $i++) {
            $this->assignInState(
                $app,
                $event,
                $programme,
                $this->createPaidIstOnEvent($app, $event, 'buyer'),
                'waiting',
            );
        }
        $queries = $this->attachQueryCounter($app);

        $this->getService($app, ProgrammeService::class)->deleteProgramme($programme);

        $this->assertLookedUpOnce($queries->getArrayCopy());
        self::assertSame(['cancelled', 'cancelled', 'cancelled'], $this->orderStatuses($app, $event));
    }

    public function testFreedProgrammesOfAParticipantLookTheirOrdersUpOnce(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        foreach (['Lezení', 'Lanovka', 'Rafty'] as $name) {
            $this->assignInState($app, $event, $this->createProgramme($app, $event, $name), $ist, 'waiting');
        }
        $queries = $this->attachQueryCounter($app);

        self::assertCount(3, $this->enrolmentService($app)->freeAllProgrammes($ist));

        $this->assertLookedUpOnce($queries->getArrayCopy());
        self::assertSame(['cancelled', 'cancelled', 'cancelled'], $this->orderStatuses($app, $event));
    }

    public function testFailedEmailDoesNotStopTheAdmin(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení');
        $first = $this->createPaidIstOnEvent($app, $event, 'first');
        $this->assignInState($app, $event, $programme, $first, 'waiting');
        $second = $this->createPaidIstOnEvent($app, $event, 'second');
        $this->assignInState($app, $event, $programme, $second, 'waiting');
        $firstEmail = $first->getUserButNotNull()->email;
        $this->getService($app, EventDispatcherInterface::class)->addListener(
            MessageEvent::class,
            static function (MessageEvent $messageEvent) use ($firstEmail): void {
                if ($messageEvent->getEnvelope()->getRecipients()[0]->getAddress() === $firstEmail) {
                    throw new RuntimeException('mail server is down');
                }
            },
        );
        $this->expectLog(Level::Error, 'Failed to send an email about an order');
        $sentTo = $this->captureSentMessageRecipients($app);

        $this->getService($app, ProgrammeService::class)->deleteProgramme($programme);

        self::assertSame([$second->getUserButNotNull()->email], $sentTo->getArrayCopy());
        self::assertSame(['cancelled', 'cancelled'], $this->orderStatuses($app, $event));
        self::assertSame([$this->ordersOf($app, $event)[1]->id], $this->loggedOrderIds());
    }

    public function testPayerWithoutAnEmailDoesNotStopTheAdmin(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $programme = $this->createProgramme($app, $event, 'Lezení');
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $this->assignInState($app, $event, $programme, $ist, 'waiting');
        $user = $ist->getUserButNotNull();
        $user->email = '';
        $this->getService($app, UserRepository::class)->persist($user);
        $this->expectLog(Level::Error, 'Failed to send an email about an order');

        $this->enrolmentService($app)->adminRemove($programme, $ist);

        self::assertSame(['cancelled'], $this->orderStatuses($app, $event));
        self::assertSame([$this->ordersOf($app, $event)[0]->id], $this->loggedOrderIds());
    }

    /**
     * @param array<int, string> $queries
     */
    private function assertLookedUpOnce(array $queries): void
    {
        self::assertSame(1, $this->countMatching('/^\s*SELECT.+FROM participant_order_line WHERE/s', $queries));
        self::assertSame(
            1,
            $this->countMatching('/^\s*SELECT.+FROM .?programme_enrolment.? .*deleted_at/s', $queries),
        );
    }

    /**
     * @param array<int, string> $queries
     */
    private function countMatching(string $pattern, array $queries): int
    {
        return count(array_filter($queries, static fn (string $query): bool => preg_match($pattern, $query) === 1));
    }

    /**
     * @param list<TemplatedEmail> $emails
     */
    private function assertToldAboutTheSwitch(array $emails, Participant $waiting, Participant $paid): void
    {
        self::assertSame(
            [$waiting->getUserButNotNull()->email, $paid->getUserButNotNull()->email],
            $this->recipientsOf($emails),
        );
        $sentence = 'Program Lezení je teď pro všechny a už se neplatí.';
        self::assertStringContainsString($sentence, $this->bodyOf($emails[0]));
        self::assertSame([self::DONT_PAY], $this->moneySentencesIn($this->bodyOf($emails[0])));
        self::assertStringContainsString($sentence, $this->bodyOf($emails[1]));
        self::assertSame([self::MONEY_RETURNED], $this->moneySentencesIn($this->bodyOf($emails[1])));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function assignInState(
        App $app,
        Event $event,
        Programme $programme,
        Participant $participant,
        string $state,
    ): void {
        $this->enrolmentService($app)->adminAssign($programme, $participant);
        if ($state === 'paid') {
            $this->payNewestOrder($app, $event);
        }
        if ($state === 'waived') {
            $this->getService($app, ParticipantService::class)
                ->cancelPayment($this->ordersOf($app, $event)[0]->payment, 'reason');
        }
        self::assertSame($state, $this->ordersOf($app, $event)[0]->getStatus()->value);
    }

    /**
     * @param list<TemplatedEmail> $emails
     * @return list<TemplatedEmail>
     */
    private function orderEmailsIn(array $emails): array
    {
        return array_values(array_filter(
            $emails,
            static fn (TemplatedEmail $email): bool => str_contains((string)$email->getSubject(), 'Objednávka'),
        ));
    }

    /**
     * @param list<TemplatedEmail> $emails
     * @return list<string>
     */
    private function recipientsOf(array $emails): array
    {
        return array_map(static fn (TemplatedEmail $email): string => $email->getTo()[0]->getAddress(), $emails);
    }

    private function bodyOf(TemplatedEmail $email): string
    {
        return (string)$email->getHtmlBody();
    }

    /**
     * @return list<string>
     */
    private function moneySentencesIn(string $body): array
    {
        return array_values(array_filter(
            [self::DONT_PAY, self::MONEY_RETURNED],
            static fn (string $sentence): bool => str_contains($body, $sentence),
        ));
    }

    /**
     * @return list<mixed>
     */
    private function loggedOrderIds(): array
    {
        return array_column($this->getLoggedContexts('Failed to send an email about an order'), 'orderId');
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
     * @param array<string, int> $prices
     */
    private function createProgramme(
        App $app,
        Event $event,
        string $name,
        array $prices = ['ist' => 150, 'pp' => 100],
    ): Programme {
        $programme = new Programme();
        $programme->name = $name;
        $programme->description = 'description';
        $programme->start = DateTimeUtils::getDateTime('2099-06-05 10:00');
        $programme->end = DateTimeUtils::getDateTime('2099-06-05 12:00');
        $programme->capacity = 10;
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
