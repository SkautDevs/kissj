<?php

declare(strict_types=1);

namespace Tests\Unit\Telemetry\Sentry;

use Sentry\Event;
use Sentry\Transport\Result;
use Sentry\Transport\ResultStatus;
use Sentry\Transport\TransportInterface;

class RecordingTransport implements TransportInterface
{
    public ?Event $sentEvent = null;

    public function send(Event $event): Result
    {
        $this->sentEvent = $event;

        return new Result(ResultStatus::success(), $event);
    }

    public function close(?int $timeout = null): Result
    {
        return new Result(ResultStatus::success());
    }
}
