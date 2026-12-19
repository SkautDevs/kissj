<?php

declare(strict_types=1);

namespace kissj\BankPayment;

use GuzzleHttp\Psr7\Utils;
use h4kuna\Fio\Exceptions\ServiceUnavailable;
use h4kuna\Fio\Read\Json;
use h4kuna\Fio\Read\TransactionList;
use h4kuna\Fio\Utils\Fio;
use JsonException;
use kissj\Application\DateTimeUtils;
use Psr\Http\Message\ResponseInterface;
use stdClass;

class FioJsonReader extends Json
{
    public function create(ResponseInterface $response): TransactionList
    {
        if ($response->getStatusCode() === 422) {
            return parent::create($response);
        }

        $content = Fio::getContents($response);

        try {
            $json = $content === '' ? null : json_decode($content, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            return parent::create($response->withBody(Utils::streamFor($content)));
        }

        if ($json instanceof stdClass === false || isset($json->accountStatement) === false) {
            throw new ServiceUnavailable(sprintf(
                'Fio response without account statement: %d %s',
                $response->getStatusCode(),
                $response->getReasonPhrase(),
            ));
        }

        $this->addOffsetToDates($json->accountStatement);

        $body = json_encode(
            $json,
            JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        return parent::create($response->withBody(Utils::streamFor($body)));
    }

    // Temporary until https://github.com/h4kuna/fio/pull/70 is released
    private function addOffsetToDates(mixed $statement): void
    {
        if ($statement instanceof stdClass === false) {
            return;
        }

        $info = $statement->info ?? null;
        if ($info instanceof stdClass) {
            $this->addOffsetToProperty($info, 'dateStart');
            $this->addOffsetToProperty($info, 'dateEnd');
        }

        $transactionList = $statement->transactionList ?? null;
        $transactions = $transactionList instanceof stdClass ? ($transactionList->transaction ?? null) : null;
        if (is_array($transactions)) {
            foreach ($transactions as $transaction) {
                $this->addOffsetToMoveDate($transaction);
            }
        }
    }

    private function addOffsetToMoveDate(mixed $transaction): void
    {
        $column = $transaction instanceof stdClass ? ($transaction->column0 ?? null) : null;
        if ($column instanceof stdClass) {
            $this->addOffsetToProperty($column, 'value');
        }
    }

    private function addOffsetToProperty(stdClass $object, string $property): void
    {
        $value = $object->{$property} ?? null;
        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1) {
            $object->{$property} = $value . $this->getOffsetOnDate($value);
        }
    }

    private function getOffsetOnDate(string $date): string
    {
        return DateTimeUtils::getDateTime($date)->format('O');
    }
}
