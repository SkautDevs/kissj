<?php

declare(strict_types=1);

namespace Tests\Unit\BankPayment;

use DateTimeImmutable;
use GuzzleHttp\Psr7\Response;
use h4kuna\Fio\Exceptions\LowAuthorization;
use h4kuna\Fio\Exceptions\ServiceUnavailable;
use h4kuna\Fio\Read\Transaction;
use kissj\BankPayment\FioJsonReader;
use PHPUnit\Framework\TestCase;

class FioJsonReaderTest extends TestCase
{
    public function testEmptyBodyThrowsServiceUnavailable(): void
    {
        $this->expectException(ServiceUnavailable::class);
        $this->expectExceptionMessage('Fio response without account statement: 200 OK');

        (new FioJsonReader())->create(new Response(200, [], ''));
    }

    public function testBodyWithoutAccountStatementThrowsServiceUnavailable(): void
    {
        $this->expectException(ServiceUnavailable::class);
        $this->expectExceptionMessage('Fio response without account statement: 200 OK');

        (new FioJsonReader())->create(new Response(200, [], '{}'));
    }

    public function testInvalidJsonThrowsServiceUnavailable(): void
    {
        $this->expectException(ServiceUnavailable::class);

        (new FioJsonReader())->create(new Response(200, [], 'not json'));
    }

    public function testInsufficientAuthorizationKeepsLibraryException(): void
    {
        $this->expectException(LowAuthorization::class);

        (new FioJsonReader())->create(new Response(422, [], ''));
    }

    public function testStatementBodyIsParsed(): void
    {
        $body = '{"accountStatement":{"info":{"idLastDownload":100,"idTo":101},"transactionList":{"transaction":['
            . '{"column0":{"value":"2026-10-01+0200"},"column1":{"value":500.0},"column22":{"value":101}}]}}}';

        $transactionList = (new FioJsonReader())->create(new Response(200, [], $body));

        self::assertSame(101, $transactionList->getInfo()->idTo);
        $transactions = iterator_to_array($transactionList, false);
        self::assertCount(1, $transactions);
        $transaction = $transactions[0];
        self::assertInstanceOf(Transaction::class, $transaction);
        self::assertSame(101, $transaction->moveId);
    }

    public function testDatesWithoutOffsetGetThePragueOffsetOfThatDay(): void
    {
        $body = '{"accountStatement":{"info":{"dateStart":"2026-12-18","dateEnd":"2026-07-01","idTo":101},'
            . '"transactionList":{"transaction":['
            . '{"column0":{"value":"2026-12-18"},"column1":{"value":500.0},"column22":{"value":101}}]}}}';

        $transactionList = (new FioJsonReader())->create(new Response(200, [], $body));

        $info = $transactionList->getInfo();
        self::assertInstanceOf(DateTimeImmutable::class, $info->dateStart);
        self::assertSame('2026-12-18 00:00:00 +01:00', $info->dateStart->format('Y-m-d H:i:s P'));
        self::assertInstanceOf(DateTimeImmutable::class, $info->dateEnd);
        self::assertSame('2026-07-01 00:00:00 +02:00', $info->dateEnd->format('Y-m-d H:i:s P'));
        $transaction = iterator_to_array($transactionList, false)[0];
        self::assertInstanceOf(Transaction::class, $transaction);
        self::assertSame('2026-12-18 00:00:00 +01:00', $transaction->moveDate->format('Y-m-d H:i:s P'));
        self::assertSame(500.0, $transaction->amount);
    }

    public function testDatesWithOffsetStayAsFioSentThem(): void
    {
        $body = '{"accountStatement":{"info":{"dateStart":"2026-10-01+0200","dateEnd":"2026-10-02+0200"},'
            . '"transactionList":{"transaction":[]}}}';

        $info = (new FioJsonReader())->create(new Response(200, [], $body))->getInfo();

        self::assertInstanceOf(DateTimeImmutable::class, $info->dateStart);
        self::assertSame('2026-10-01 00:00:00 +02:00', $info->dateStart->format('Y-m-d H:i:s P'));
    }

    public function testStatementWithoutMovementsIsParsed(): void
    {
        $body = '{"accountStatement":{"info":{"dateStart":"2026-12-18","dateEnd":"2026-12-18"},'
            . '"transactionList":null}}';

        $transactionList = (new FioJsonReader())->create(new Response(200, [], $body));

        self::assertSame([], iterator_to_array($transactionList, false));
    }
}
