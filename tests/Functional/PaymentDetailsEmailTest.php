<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Mailer\Mailer;
use kissj\Order\ParticipantOrderRepository;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentStatus;
use Tests\AppTestCase;

class PaymentDetailsEmailTest extends AppTestCase
{
    public function testEveryEmailAboutAPaymentCarriesTheSameDetails(): void
    {
        $app = $this->getTestApp();
        $event = $this->getNavigamusTestEvent($app);
        $this->initializeMailerSettings($app, $event);
        $ist = $this->createPaidIstOnEvent($app, $event, 'payer');
        $payment = $this->createFinancesPayment($app, $event, PaymentStatus::Waiting, '500', participant: $ist);
        $payment->variableSymbol = '1234567890';
        $payment->note = 'Jan & Eva';
        $payment->iban = 'CZ6508000000192000145399';
        $payment->swift = 'GIBACZPX';
        $payment->accountNumber = '19-2000145399/0800';
        $payment->constantSymbol = '0308';
        $this->getService($app, PaymentRepository::class)->persist($payment);
        $order = $this->getService($app, ParticipantOrderRepository::class)->create($ist, $payment);
        $mailer = $this->getService($app, Mailer::class);

        $emails = $this->captureEmails($app, static function () use ($mailer, $ist, $payment, $order): void {
            $mailer->sendRegistrationApprovedWithPayment($ist, $payment);
            $mailer->sendRegistrationApprovedWithNonFirstPayment($ist, $payment);
            $mailer->sendPaymentPriceChanged($ist, $payment, 'reason');
            $mailer->sendOrderPlaced($order);
        });

        self::assertCount(4, $emails);
        foreach ($emails as $email) {
            self::assertStringContainsString(
                '<h3><u>Platební údaje</u></h3>'
                . ' <h4>SWIFT: GIBACZPX</h4>'
                . ' <h4>Číslo účtu: 19-2000145399/0800</h4>'
                . ' <h4>Cena: 500 Kč</h4>'
                . ' <h4>Variabilní symbol: 1234567890</h4>'
                . ' <h4>Konstantní symbol: 0308</h4>'
                . ' <h4>Zpráva pro příjemce: Jan &amp; Eva</h4>'
                . ' <h3><u>QR platba</u></h3>'
                . ' <img src="cid:qr_payment" alt="QR payment code"/>',
                (string)preg_replace('/\s+/', ' ', (string)$email->getHtmlBody()),
            );
        }
    }
}
