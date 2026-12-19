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

    /** @var list<Event> */
    public array $sentEvents = [];

    public function __construct(private readonly bool $fails = false)
    {
    }

    public function send(Event $event): Result
    {
        $this->sentEvent = $event;
        $this->sentEvents[] = $event;

        if ($this->fails) {
            return new Result(ResultStatus::failed(), $event);
        }

        return new Result(ResultStatus::success(), $event);
    }

    public function close(?int $timeout = null): Result
    {
        return new Result(ResultStatus::success());
    }
}
