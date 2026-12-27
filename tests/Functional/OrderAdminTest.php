<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Order\OrderLineData;
use kissj\Order\OrderService;
use kissj\Order\ParticipantOrder;
use kissj\Order\ParticipantOrderRepository;
use kissj\Order\Price;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantRole;
use kissj\Participant\ParticipantService;
use kissj\Participant\Patrol\PatrolService;
use kissj\Payment\Payment;
use kissj\Payment\PaymentService;
use kissj\Payment\PaymentStatus;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeEnrolmentRepository;
use kissj\Programme\ProgrammeRepository;
use kissj\User\UserRole;
use kissj\User\UserStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Tests\AppTestCase;

class OrderAdminTest extends AppTestCase
{
    public function testListShowsOrdersOfTheEventOnly(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $leader = $this->createPatrolMemberOnEvent($app, $event, 'member')->patrolLeader;
        $leader->nickname = 'Akela';
        $this->getService($app, ParticipantRepository::class)->persist($leader);
        $order = $this->placeOrder($app, $event, $leader, 'Lezení', new Price(200, 100, 6));
        $otherEvent = $this->getTypedTestEvent($app, 'navigamus', 'other-navigamus');
        $otherOrder = $this->placeOrder(
            $app,
            $otherEvent,
            $this->createPaidIstOnEvent($app, $otherEvent, 'stranger'),
            'Cizí program',
        );

        $body = $this->fetchOrdersPage($app, $event);

        $card = $this->cardBody($body, 'order-' . $order->id);
        self::assertStringContainsString('Akela', $card);
        self::assertStringContainsString('vedoucí patroly', $card);
        self::assertStringContainsString($leader->getUserButNotNull()->email, $card);
        self::assertStringContainsString('Lezení: 800 Kč', $card);
        self::assertStringContainsString('vedoucí 200 Kč, členové 6 × 100 Kč', $card);
        self::assertStringContainsString($order->payment->variableSymbol, $card);
        self::assertStringContainsString($order->payment->due->format('d. m. Y'), $card);
        self::assertStringContainsString('čeká na platbu', $card);
        self::assertStringNotContainsString($otherOrder->payment->variableSymbol, $body);
        self::assertStringNotContainsString('Cizí program', $body);
    }

    public function testListQueryCountDoesNotGrowWithOrders(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $this->placeOrdersOfDifferentPayers($app, $event, 2);
        $queriesWithFourOrders = $this->countListQueries($app, $event);

        $this->placeOrdersOfDifferentPayers($app, $event, 3);
        $queriesWithTenOrders = $this->countListQueries($app, $event);

        self::assertSame(10, substr_count($this->fetchOrdersPage($app, $event), 'Lezení'));
        self::assertSame($queriesWithFourOrders, $queriesWithTenOrders);
    }

    public function testOnlyWaitingOrderHasPaymentButtons(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $paid = $this->placeOrder($app, $event, $ist, 'Lezení');
        $this->payNewestOrder($app, $event);
        $waiting = $this->placeOrder($app, $event, $ist, 'Lanovka');

        $body = $this->fetchOrdersPage($app, $event);

        $waitingCard = $this->cardBody($body, 'order-' . $waiting->id);
        self::assertStringContainsString('/payments/confirmPayment/' . $waiting->payment->id . '"', $waitingCard);
        self::assertStringContainsString('/payments/cancelPayment/' . $waiting->payment->id . '"', $waitingCard);
        self::assertStringNotContainsString('/payments/changePrice/', $waitingCard);
        self::assertStringNotContainsString('/refunded"', $waitingCard);
        $paidCard = $this->cardBody($body, 'order-' . $paid->id);
        self::assertStringNotContainsString('/payments/', $paidCard);
        self::assertStringNotContainsString('/refunded"', $paidCard);
    }

    public function testLineNamesTheMemberAndSurvivesTheirDeletion(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $member = $this->createPatrolMemberOnEvent($app, $event, 'Bobek');
        $order = $this->placeOrder($app, $event, $member, 'Lezení');

        $card = $this->cardBody($this->fetchOrdersPage($app, $event), 'order-' . $order->id);
        self::assertStringContainsString('za člena: ' . $member->getFullName(), $card);

        $this->getService($app, PatrolService::class)->deletePatrolParticipant($member);

        $card = $this->cardBody($this->fetchOrdersPage($app, $event), 'order-' . $order->id);
        self::assertStringContainsString('Lezení: 150 Kč', $card);
        self::assertStringContainsString('zrušená', $card);
        self::assertStringNotContainsString('za člena', $card);
    }

    public function testFilterShowsOnlyOrdersOfTheStatus(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $toRefund = $this->placeOrderToRefund($app, $event, $ist, 'Lezení');
        $waiting = $this->placeOrder($app, $event, $ist, 'Lanovka');

        $body = $this->fetchOrdersPage($app, $event, ['status' => 'toRefund']);

        self::assertStringContainsString('id="order-' . $toRefund->id . '"', $body);
        self::assertStringNotContainsString('id="order-' . $waiting->id . '"', $body);
        self::assertMatchesRegularExpression('~orders"[^>]*>\s*Všechny \(2\)~', $body);
        self::assertMatchesRegularExpression('~\?status=waiting"[^>]*>\s*čeká na platbu \(1\)~', $body);
        self::assertMatchesRegularExpression('~\?status=toRefund"[^>]*>\s*k vrácení peněz \(1\)~', $body);
        self::assertMatchesRegularExpression('~\?status=refunded"[^>]*>\s*peníze vráceny \(0\)~', $body);

        $bodyWithUnknownStatus = $this->fetchOrdersPage($app, $event, ['status' => 'nonsense']);
        self::assertStringContainsString('id="order-' . $toRefund->id . '"', $bodyWithUnknownStatus);
        self::assertStringContainsString('id="order-' . $waiting->id . '"', $bodyWithUnknownStatus);
    }

    public function testMarkingRefundedMovesTheOrder(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $order = $this->placeOrderToRefund(
            $app,
            $event,
            $this->createPaidIstOnEvent($app, $event, 'buyer'),
            'Lezení',
        );
        $refundPath = $this->urlFor($app, 'admin-order-refunded', $event, ['orderId' => (string)$order->id]);

        $body = $this->fetchOrdersPage($app, $event);
        $card = $this->cardBody($body, 'order-' . $order->id);
        self::assertStringContainsString('action="' . $refundPath . '"', $card);
        self::assertStringContainsString('data-confirm="', $card);
        self::assertStringContainsString('Peníze vráceny', $card);
        self::assertStringContainsString('/js/confirm-submit.js', $body);

        $response = $this->requestAsAdmin($app, $event, $refundPath, 'POST');

        self::assertSame(302, $response->getStatusCode());
        self::assertSame(
            $this->urlFor($app, 'admin-orders', $event) . '?status=toRefund',
            $response->getHeaderLine('Location'),
        );
        self::assertSame('refunded', $this->loadOrder($app, $event, $order)->getStatus()->value);
        self::assertStringNotContainsString(
            '/refunded"',
            $this->cardBody($this->fetchOrdersPage($app, $event), 'order-' . $order->id),
        );
    }

    public function testMarkingRefundedTwiceIsRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $order = $this->placeOrderToRefund(
            $app,
            $event,
            $this->createPaidIstOnEvent($app, $event, 'buyer'),
            'Lezení',
        );
        $refundPath = $this->urlFor($app, 'admin-order-refunded', $event, ['orderId' => (string)$order->id]);
        $adminApp = $this->loginAdminForEvent($app, $event);
        $adminApp->handle($this->createRequest($refundPath, 'POST'));
        self::assertSame(['Peníze za objednávku jsou označené jako vrácené.'], $this->flashed($adminApp));
        $rowAfterFirstPost = $this->loadOrder($app, $event, $order)->getRowData();

        $followed = $this->requestFollowingRedirects($this->createRequest($refundPath, 'POST'));

        $this->assertRefusedTo(
            $app,
            $followed,
            $event,
            'admin-dashboard',
            'warning',
            'flash.warning.orderNotToRefund',
        );
        self::assertSame($rowAfterFirstPost, $this->loadOrder($app, $event, $order)->getRowData());
    }

    public function testOrderOfAnotherEventIsNotFound(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $otherEvent = $this->getTypedTestEvent($app, 'navigamus', 'other-navigamus');
        $order = $this->placeOrderToRefund(
            $app,
            $otherEvent,
            $this->createPaidIstOnEvent($app, $otherEvent, 'stranger'),
            'Lezení',
        );

        $response = $this->requestAsAdmin(
            $app,
            $event,
            $this->urlFor($app, 'admin-order-refunded', $event, ['orderId' => (string)$order->id]),
            'POST',
        );

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('toRefund', $this->loadOrder($app, $otherEvent, $order)->getStatus()->value);
    }

    #[DataProvider('refusedRoleProvider')]
    public function testOnlyFullAdminReachesOrders(UserRole $role): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $order = $this->placeOrderToRefund(
            $app,
            $event,
            $this->createPaidIstOnEvent($app, $event, 'buyer'),
            'Lezení',
        );

        $listResponse = $this->requestAsAdmin($app, $event, $this->urlFor($app, 'admin-orders', $event), role: $role);
        $this->assertRedirectedToLanding($app, $event, $listResponse);

        $refundResponse = $this->requestAsAdmin(
            $app,
            $event,
            $this->urlFor($app, 'admin-order-refunded', $event, ['orderId' => (string)$order->id]),
            'POST',
            role: $role,
        );
        $this->assertRedirectedToLanding($app, $event, $refundResponse);
        self::assertSame('toRefund', $this->loadOrder($app, $event, $order)->getStatus()->value);
    }

    /**
     * @return array<string, array{UserRole}>
     */
    public static function refusedRoleProvider(): array
    {
        return [
            'contingent admin' => [UserRole::ContingentAdminCs],
            'programme admin' => [UserRole::ProgrammeAdmin],
            'ist admin' => [UserRole::IstAdmin],
        ];
    }

    public function testDetailOfThePayerNamesPaymentsAndLocksThePriceOfAnOrder(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $feePayment = $this->createFinancesPayment($app, $event, PaymentStatus::Waiting, '500', participant: $ist);
        $orderPayment = $this->placeOrder($app, $event, $ist, 'Lezení')->payment;
        $this->getService($app, PaymentService::class)->createAndPersistNewCustomPayment($ist, 300, 'sleva pro Jana');

        $body = $this->fetchDetail($app, $event, $ist);

        self::assertStringContainsString('Účel platby: <b>Registrace</b>', $body);
        self::assertStringContainsString('Účel platby: <b>Lezení</b>', $body);
        self::assertStringContainsString('Účel platby: <b>sleva pro Jana</b>', $body);
        self::assertStringContainsString('/payments/changePrice/' . $feePayment->id . '"', $body);
        self::assertStringNotContainsString('/payments/changePrice/' . $orderPayment->id . '"', $body);
        self::assertStringContainsString('/payments/cancelPayment/' . $orderPayment->id . '"', $body);
        self::assertStringContainsString('/payments/confirmPayment/' . $orderPayment->id . '"', $body);
    }

    public function testDetailNamesNoPurposeWithoutPaidProgrammes(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTypedTestEvent($app, 'default', 'default-without-purpose');
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);
        $payment = $this->createFinancesPayment($app, $event, PaymentStatus::Waiting, '500', participant: $ist);

        $body = $this->fetchDetail($app, $event, $ist);

        self::assertStringContainsString('/payments/changePrice/' . $payment->id . '"', $body);
        self::assertStringNotContainsString('Účel platby', $body);
    }

    public function testReasonOfAnAddedPaymentIsEscapedOnce(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved);

        $response = $this->requestAsAdmin(
            $app,
            $event,
            $this->urlFor($app, 'admin-add-new-payment', $event, ['participantId' => (string)$ist->id]),
            'POST',
            ['price' => '300', 'reason' => 'sleva "pro Jana" <b>'],
        );

        self::assertSame(302, $response->getStatusCode());
        self::assertStringContainsString(
            'Účel platby: <b>sleva &quot;pro Jana&quot; &lt;b&gt;</b>',
            $this->fetchDetail($app, $event, $ist),
        );
    }

    public function testReasonOfAChangedPriceIsEscapedOnce(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $payment = $this->createWaitingPayment($app, $event, false);
        $path = $this->urlFor($app, 'admin-change-payment-price', $event, ['paymentId' => (string)$payment->id]);
        $adminApp = $this->loginAdminForEvent($app, $event);

        $emails = $this->captureEmails($adminApp, fn () => $adminApp->handle($this->createRequest(
            $path,
            'POST',
            ['newPrice' => '300', 'reason' => 'sleva "pro Jana" <b>'],
        )));

        $escapedReason = 'sleva &quot;pro Jana&quot; &lt;b&gt;';
        self::assertCount(1, $emails);
        self::assertStringContainsString($escapedReason, (string)$emails[0]->getHtmlBody());
        self::assertStringContainsString(
            'Účel platby: <b>' . $escapedReason . '</b>',
            $this->fetchDetail($app, $event, $payment->participant),
        );
    }

    public function testPriceFormOfAnOrderPaymentIsRefused(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $payment = $this->placeOrder(
            $app,
            $event,
            $this->createPaidIstOnEvent($app, $event, 'buyer'),
            'Lezení',
        )->payment;
        $app = $this->loginAdminForEvent($app, $event);

        $followed = $this->requestFollowingRedirects($this->createRequest(
            $this->urlFor($app, 'admin-show-change-payment-price', $event, ['paymentId' => (string)$payment->id]),
        ));

        $this->assertRefusedTo(
            $app,
            $followed,
            $event,
            'admin-dashboard',
            'warning',
            'flash.warning.orderPaymentPriceFixed',
        );
        self::assertStringNotContainsString('name="newPrice"', (string)$followed->response->getBody());
    }

    #[DataProvider('paymentActionProvider')]
    public function testPaymentActionReturnsToTheListOfThePayment(
        bool $isForOrder,
        string $actionRoute,
        string $expectedStatus,
        string $expectedRoute,
        string $expectedFlash,
    ): void {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $payment = $this->createWaitingPayment($app, $event, $isForOrder);

        $adminApp = $this->loginAdminForEvent($app, $event);

        $response = $adminApp->handle($this->createRequest(
            $this->urlFor($app, $actionRoute, $event, ['paymentId' => (string)$payment->id]),
            'POST',
            ['reason' => 'reason'],
        ));

        self::assertSame([$expectedFlash], $this->flashed($adminApp));
        self::assertSame(302, $response->getStatusCode());
        self::assertSame($this->urlFor($app, $expectedRoute, $event), $response->getHeaderLine('Location'));
        $freshPayment = array_values(array_filter(
            $this->getFreshParticipant($app, $payment->participant)->getPayments(),
            static fn (Payment $candidate): bool => $candidate->id === $payment->id,
        ))[0];
        self::assertSame($expectedStatus, $freshPayment->status->value);
    }

    /**
     * @return array<string, array{bool, string, string, string, string}>
     */
    public static function paymentActionProvider(): array
    {
        $cancelledFlash = 'Platba stornována, e-mail s důvodem odeslán';

        return [
            'confirmed order' => [
                true,
                'admin-confirm-payment',
                'paid',
                'admin-orders',
                'Platba objednávky byla potvrzena.',
            ],
            'cancelled order' => [true, 'admin-cancel-payment', 'canceled', 'admin-orders', $cancelledFlash],
            'confirmed registration' => [
                false,
                'admin-confirm-payment',
                'paid',
                'admin-show-payments',
                'Platba účastníka byla potvrzena, e-mail o potvrzení byl odeslán',
            ],
            'cancelled registration' => [
                false,
                'admin-cancel-payment',
                'canceled',
                'admin-show-payments',
                $cancelledFlash,
            ],
        ];
    }

    /**
     * @param list<string> $shownKeys
     * @param list<string> $hiddenKeys
     */
    #[DataProvider('cancelPageProvider')]
    public function testCancelPageTellsWhatHappensToThePlace(
        bool $isForOrder,
        array $shownKeys,
        array $hiddenKeys,
        string $backRoute,
    ): void {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $payment = $this->createWaitingPayment($app, $event, $isForOrder);

        $response = $this->requestAsAdmin(
            $app,
            $event,
            $this->urlFor($app, 'admin-cancel-payment-show', $event, ['paymentId' => (string)$payment->id]),
        );

        self::assertSame(200, $response->getStatusCode());
        $body = (string)$response->getBody();
        foreach ($shownKeys as $shownKey) {
            self::assertNotSame($shownKey, $this->translate($app, $shownKey));
            self::assertStringContainsString($this->translate($app, $shownKey), $body);
        }
        foreach ($hiddenKeys as $hiddenKey) {
            self::assertStringNotContainsString($this->translate($app, $hiddenKey), $body);
        }
        self::assertStringContainsString('href="' . $this->urlFor($app, $backRoute, $event) . '"', $body);
    }

    /**
     * @return array<string, array{bool, list<string>, list<string>, string}>
     */
    public static function cancelPageProvider(): array
    {
        $orderKeys = ['cancelPayment-admin.orderPlaceStays', 'cancelPayment-admin.orderTransferOnTheWay'];
        $registrationKeys = ['cancelPayment-admin.participantNeedsToKnow'];

        return [
            'order' => [true, $orderKeys, $registrationKeys, 'admin-orders'],
            'registration' => [false, $registrationKeys, $orderKeys, 'admin-show-payments'],
        ];
    }

    public function testDashboardLinkTellsTheNumberOfOrdersToRefund(): void
    {
        $app = $this->getTestApp();
        $event = $this->prepareEvent($app);
        $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');
        $this->placeOrder($app, $event, $ist, 'Propadlý program');
        $this->getService($app, OrderService::class)->expireDue($event, DateTimeUtils::getDateTime('+20 days'));
        $expiredAfterCancel = $this->placeOrderToRefund($app, $event, $ist, 'Propadlý zrušený program');
        $expiredAfterCancel->expiredAt = DateTimeUtils::getDateTime();
        $this->getService($app, ParticipantOrderRepository::class)->persist($expiredAfterCancel);
        $this->getService($app, ParticipantService::class)
            ->cancelPayment($this->placeOrder($app, $event, $ist, 'Odpuštěný program')->payment, 'reason');
        $this->placeOrderToRefund($app, $event, $ist, 'Lezení');
        $this->placeOrderToRefund($app, $event, $ist, 'Lanovka');
        $refunded = $this->placeOrderToRefund($app, $event, $ist, 'Lukostřelba');
        $this->getService($app, OrderService::class)->markRefunded($refunded);
        $this->placeOrder($app, $event, $ist, 'Zaplacený program');
        $this->payNewestOrder($app, $event);
        $this->releaseOrder($app, $event, $this->placeOrder($app, $event, $ist, 'Zrušený program'));
        $this->placeOrder($app, $event, $ist, 'Čekající program');
        $otherEvent = $this->getTypedTestEvent($app, 'navigamus', 'other-navigamus');
        $stranger = $this->createPaidIstOnEvent($app, $otherEvent, 'stranger');
        $this->placeOrderToRefund($app, $otherEvent, $stranger, 'Cizí program');

        self::assertSame(
            [
                'waiting',
                'cancelled',
                'paid',
                'refunded',
                'toRefund',
                'toRefund',
                'waived',
                'expired',
                'expired',
            ],
            array_map(
                static fn (ParticipantOrder $order): string => $order->getStatus()->value,
                $this->ordersOf($app, $event),
            ),
        );

        $body = $this->fetchAdminDashboard($app, $event);

        self::assertMatchesRegularExpression(
            '~href="' . $this->urlFor($app, 'admin-orders', $event) . '"[^>]*>\s*Objednávky \(k vrácení peněz: 2\)~',
            $body,
        );
    }

    public function testDashboardLinkIsMissingOnTheDefaultEventType(): void
    {
        $app = $this->getTestApp();
        $event = $this->getTypedTestEvent($app, 'default', 'default-without-orders');

        self::assertStringNotContainsString(
            $this->urlFor($app, 'admin-orders', $event),
            $this->fetchAdminDashboard($app, $event),
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function prepareEvent(App $app): Event
    {
        $event = $this->getNavigamusTestEvent($app);
        $this->initializeMailerSettings($app, $event);

        return $event;
    }

    /**
     * @param App<ContainerInterface> $app
     * @param array<string, string> $query
     */
    private function fetchOrdersPage(App $app, Event $event, array $query = []): string
    {
        $response = $this->loginAdminForEvent($app, $event)->handle(
            $this->createRequest($this->urlFor($app, 'admin-orders', $event))->withQueryParams($query),
        );
        self::assertSame(200, $response->getStatusCode());

        return (string)$response->getBody();
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function fetchDetail(App $app, Event $event, Participant $participant): string
    {
        $response = $this->requestAsAdmin(
            $app,
            $event,
            $this->urlFor($app, 'admin-mend-participant', $event, ['participantId' => (string)$participant->id]),
        );
        self::assertSame(200, $response->getStatusCode());

        return (string)$response->getBody();
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function fetchAdminDashboard(App $app, Event $event): string
    {
        $response = $this->requestAsAdmin($app, $event, $this->urlFor($app, 'admin-dashboard', $event));
        self::assertSame(200, $response->getStatusCode());

        return (string)$response->getBody();
    }

    /**
     * @param App<ContainerInterface> $app
     * @param array<string, string> $body
     */
    private function requestAsAdmin(
        App $app,
        Event $event,
        string $path,
        string $method = 'GET',
        array $body = [],
        UserRole $role = UserRole::Admin,
    ): ResponseInterface {
        return $this->loginAdminForEvent($app, $event, $role)->handle($this->createRequest($path, $method, $body));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function placeOrdersOfDifferentPayers(App $app, Event $event, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->placeOrder($app, $event, $this->createPaidIstOnEvent($app, $event, 'buyer'), 'Lezení');
            $this->placeOrder($app, $event, $this->createPatrolMemberOnEvent($app, $event, 'member'), 'Lezení');
        }
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function countListQueries(App $app, Event $event): int
    {
        $adminApp = $this->loginAdminForEvent($app, $event);

        return $this->countQueriesOf(
            $adminApp,
            $this->attachQueryCounter($adminApp),
            $this->createRequest($this->urlFor($app, 'admin-orders', $event)),
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createWaitingPayment(App $app, Event $event, bool $isForOrder): Payment
    {
        if ($isForOrder) {
            $ist = $this->createPaidIstOnEvent($app, $event, 'buyer');

            return $this->placeOrder($app, $event, $ist, 'Lezení')->payment;
        }

        return $this->createFinancesPayment(
            $app,
            $event,
            PaymentStatus::Waiting,
            '500',
            participant: $this->createParticipantWithStatus($app, 'ist', $event, UserStatus::Approved),
        );
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function placeOrder(
        App $app,
        Event $event,
        Participant $participant,
        string $programmeName,
        Price $price = new Price(150, 0, 0),
    ): ParticipantOrder {
        $enrolment = $this->getService($app, ProgrammeEnrolmentRepository::class)->create(
            $this->createProgramme($app, $event, $programmeName),
            $participant,
        );

        return $this->loadOrder($app, $event, $this->getService($app, OrderService::class)->place(
            $participant,
            [new OrderLineData($programmeName, $price, $enrolment)],
        ));
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function placeOrderToRefund(
        App $app,
        Event $event,
        Participant $participant,
        string $programmeName,
    ): ParticipantOrder {
        $order = $this->placeOrder($app, $event, $participant, $programmeName);
        $this->getService($app, PaymentService::class)->confirmPayment($order->payment);
        $releasedOrder = $this->releaseOrder($app, $event, $order);
        self::assertSame('toRefund', $releasedOrder->getStatus()->value);

        return $releasedOrder;
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function releaseOrder(App $app, Event $event, ParticipantOrder $order): ParticipantOrder
    {
        $enrolment = array_values($order->lines)[0]->programmeEnrolment;
        self::assertNotNull($enrolment);
        $this->getService($app, OrderService::class)->releaseAll([$enrolment]);

        return $this->loadOrder($app, $event, $order);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function loadOrder(App $app, Event $event, ParticipantOrder $order): ParticipantOrder
    {
        return $this->getService($app, ParticipantOrderRepository::class)->getById($order->id, $event);
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function createProgramme(App $app, Event $event, string $name): Programme
    {
        $programme = new Programme();
        $programme->name = $name;
        $programme->description = 'description';
        $programme->start = DateTimeUtils::getDateTime('+30 days');
        $programme->end = DateTimeUtils::getDateTime('+30 days')->modify('+2 hours');
        $programme->capacity = 10;
        $programme->isAutoenrolled = false;
        $programme->event = $event;
        $programme->section = $this->createProgrammeSection($app->getContainer(), $event);
        $programme->subcamps = [];
        $programme->roles = ParticipantRole::all();
        $programme->prices = [];
        $this->getService($app, ProgrammeRepository::class)->persist($programme);

        return $programme;
    }
}
