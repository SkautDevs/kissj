<?php

declare(strict_types=1);

namespace Tests\Unit\Payment;

use kissj\Application\DateTimeUtils;
use kissj\Payment\Payment;
use kissj\Payment\PaymentStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PaymentTest extends TestCase
{
    #[DataProvider('provideGetQrCode')]
    public function testGetQrCode(
        Payment $payment,
        string $expectedQrCode,
    ): void {
        self::assertSame($expectedQrCode, $payment->getQrPaymentString());
    }

    /**
     * @return array<string, array<Payment|string>>
     */
    public static function provideGetQrCode(): array
    {
        $examplePayment0 = new Payment();
        $examplePayment0->variableSymbol = '1212';
        $examplePayment0->constantSymbol = '';
        $examplePayment0->price = '999';
        $examplePayment0->currency = 'CZK';
        $examplePayment0->status = PaymentStatus::Waiting;
        $examplePayment0->purpose = 'fee';
        $examplePayment0->accountNumber = '';
        $examplePayment0->iban = 'CZ5608000000000002171532';
        $examplePayment0->swift = '';
        $examplePayment0->due = DateTimeUtils::getDateTime('2015-05-18');
        $examplePayment0->note = 'Zpráva ěščŘŽÝÁíé';

        $examplePayment1 = new Payment();
        $examplePayment1->variableSymbol = '1234567890';
        $examplePayment1->constantSymbol = '0558';
        $examplePayment1->price = '450';
        $examplePayment1->currency = 'CZK';
        $examplePayment1->status = PaymentStatus::Waiting;
        $examplePayment1->purpose = 'fee';
        $examplePayment1->accountNumber = '';
        $examplePayment1->iban = 'CZ2806000000000168540115';
        $examplePayment1->swift = 'SWIFTCODE';
        $examplePayment1->due = DateTimeUtils::getDateTime('2022-05-21');
        $examplePayment1->note = 'PLATBA ZA ZBOZI';

        $examplePayment2 = new Payment();
        $examplePayment2->variableSymbol = '2630700123';
        $examplePayment2->constantSymbol = '';
        $examplePayment2->price = '9000';
        $examplePayment2->currency = 'CZK';
        $examplePayment2->status = PaymentStatus::Waiting;
        $examplePayment2->purpose = 'fee';
        $examplePayment2->accountNumber = '';
        $examplePayment2->iban = 'CZ31 2010 0000 0023 0208 4720';
        $examplePayment2->swift = 'FIOBCZPP';
        $examplePayment2->due = DateTimeUtils::getDateTime('2027-03-01');
        $examplePayment2->note = 'obrok27 Jan Novak';

        $examplePayment3 = new Payment();
        $examplePayment3->variableSymbol = '2630700124';
        $examplePayment3->constantSymbol = '';
        $examplePayment3->price = '50000';
        $examplePayment3->currency = 'HUF';
        $examplePayment3->status = PaymentStatus::Waiting;
        $examplePayment3->purpose = 'fee';
        $examplePayment3->accountNumber = '';
        $examplePayment3->iban = 'HU60 10918001-00000071-76940552';
        $examplePayment3->swift = 'bacx huhb';
        $examplePayment3->due = DateTimeUtils::getDateTime('2027-03-01');
        $examplePayment3->note = 'cej26 Jan Novak';

        $examplePayment4 = new Payment();
        $examplePayment4->variableSymbol = '2630700125';
        $examplePayment4->constantSymbol = '';
        $examplePayment4->price = '9000';
        $examplePayment4->currency = 'CZK';
        $examplePayment4->status = PaymentStatus::Waiting;
        $examplePayment4->purpose = 'fee';
        $examplePayment4->accountNumber = '';
        $examplePayment4->iban = 'CZ3120100000002302084720';
        $examplePayment4->swift = ' ';
        $examplePayment4->due = DateTimeUtils::getDateTime('2027-03-01');
        $examplePayment4->note = 'obrok27 Jan Novak';

        $examplePayment5 = new Payment();
        $examplePayment5->variableSymbol = '2630700126';
        $examplePayment5->constantSymbol = '';
        $examplePayment5->price = '9000';
        $examplePayment5->currency = 'CZK';
        $examplePayment5->status = PaymentStatus::Waiting;
        $examplePayment5->purpose = 'fee';
        $examplePayment5->accountNumber = '';
        $examplePayment5->iban = 'CZ3120100000002302084720';
        $examplePayment5->swift = 'FIOBCZPP';
        $examplePayment5->due = DateTimeUtils::getDateTime('2027-03-01');
        $examplePayment5->note = 'obrok27 *Vlci* Jan Novak';

        return [
            'examplePayment with diacritic' => [
                $examplePayment0,
                'SPD*1.0*ACC:CZ5608000000000002171532*AM:999*CC:CZK*MSG:Zprava escRZYAie*X-VS:1212',
            ],
            'examplePayment' => [
                $examplePayment1,
                'SPD*1.0*ACC:CZ2806000000000168540115+SWIFTCODE*AM:450*CC:CZK*MSG:PLATBA ZA '
                    . 'ZBOZI*X-KS:0558*X-VS:1234567890',
            ],
            'iban with spaces' => [
                $examplePayment2,
                'SPD*1.0*ACC:CZ3120100000002302084720+FIOBCZPP*AM:9000*CC:CZK*MSG:obrok27 Jan Novak*X-VS:2630700123',
            ],
            'iban with hyphens and swift with spaces' => [
                $examplePayment3,
                'SPD*1.0*ACC:HU60109180010000007176940552+BACXHUHB*AM:50000*CC:HUF*MSG:cej26 Jan Novak'
                    . '*X-VS:2630700124',
            ],
            'swift with only spaces' => [
                $examplePayment4,
                'SPD*1.0*ACC:CZ3120100000002302084720*AM:9000*CC:CZK*MSG:obrok27 Jan Novak*X-VS:2630700125',
            ],
            'note with asterisks' => [
                $examplePayment5,
                'SPD*1.0*ACC:CZ3120100000002302084720+FIOBCZPP*AM:9000*CC:CZK*MSG:obrok27 Vlci Jan Novak'
                    . '*X-VS:2630700126',
            ],
        ];
    }
}
