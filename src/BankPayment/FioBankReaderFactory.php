<?php

namespace kissj\BankPayment;

use h4kuna\Fio\FioRead;
use kissj\Event\Event;
use Psr\Http\Client\ClientInterface;

/**
 * reader needs to be created in run-time because of need dynamic multiple events during single request
 */
class FioBankReaderFactory
{
    public function __construct(private readonly ClientInterface $httpClient)
    {
    }

    public function getFioRead(Event $event): FioRead
    {
        $fioAccountName = 'fio-account-' . $event->slug;
        $fioFactory = new StrictFioFactory([
            $fioAccountName => [
                'account' => $event->accountNumber,
                'token' => $event->bankApiKey ?? '',
            ],
        ], client: $this->httpClient);

        return $fioFactory->createFioRead($fioAccountName);
    }
}
