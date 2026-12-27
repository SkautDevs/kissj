<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Event\Event;
use kissj\Order\OrderLineData;
use kissj\Order\OrderService;
use kissj\Order\Price;
use kissj\Payment\PaymentStatus;
use kissj\User\UserStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Container\ContainerInterface;
use Slim\App;
use Tests\AppTestCase;

class AdminReasonEscapingTest extends AppTestCase
{
    #[DataProvider('actionProvider')]
    public function testReasonIsEscapedOnceInTheEmail(string $action, UserStatus $status): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->initializeMailerSettings($app, $event);
        $path = $this->preparePath($app, $event, $action, $status);
        $adminApp = $this->loginAdminForEvent($app, $event);

        $emails = $this->captureEmails($adminApp, fn () => $adminApp->handle(
            $this->createRequest($path, 'POST', ['reason' => 'Tom & "Jerry" <b>']),
        ));

        self::assertCount(1, $emails);
        self::assertStringContainsString(
            'Tom &amp; &quot;Jerry&quot; &lt;b&gt;',
            (string)$emails[0]->getHtmlBody(),
        );
    }

    /**
     * @return array<string, array{string, UserStatus}>
     */
    public static function actionProvider(): array
    {
        return [
            'cancelled payment of an order' => ['cancelOrderPayment', UserStatus::Paid],
            'cancelled registration payment' => ['cancelRegistrationPayment', UserStatus::Approved],
            'returned to approval' => ['returnToApproval', UserStatus::Approved],
            'denied registration' => ['deny', UserStatus::Closed],
        ];
    }

    /**
     * @param App<ContainerInterface> $app
     */
    private function preparePath(App $app, Event $event, string $action, UserStatus $status): string
    {
        $ist = $this->createParticipantWithStatus($app, 'ist', $event, $status);
        $participantArguments = ['participantId' => (string)$ist->id];
        if ($action === 'returnToApproval') {
            return $this->urlFor($app, 'admin-return-to-approval', $event, $participantArguments);
        }
        if ($action === 'deny') {
            return $this->urlFor($app, 'admin-deny-participant', $event, $participantArguments);
        }

        $payment = $action === 'cancelOrderPayment'
            ? $this->getService($app, OrderService::class)
                ->place($ist, [new OrderLineData('Lezení', new Price(150, 0, 0), null)])->payment
            : $this->createFinancesPayment($app, $event, PaymentStatus::Waiting, '500', participant: $ist);

        return $this->urlFor($app, 'admin-cancel-payment', $event, ['paymentId' => (string)$payment->id]);
    }
}
