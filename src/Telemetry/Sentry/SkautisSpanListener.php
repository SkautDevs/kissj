<?php

declare(strict_types=1);

namespace kissj\Telemetry\Sentry;

use Sentry\SentrySdk;
use Sentry\Tracing\SpanContext;
use Sentry\Tracing\SpanStatus;
use Skautis\SkautisQuery;

readonly class SkautisSpanListener
{
    public function __invoke(SkautisQuery $query): void
    {
        $parent = SentrySdk::getCurrentHub()->getSpan();
        if ($parent === null || $parent->getSampled() !== true) {
            return;
        }

        $endTimestamp = microtime(true);
        $context = (new SpanContext())
            ->setOp('http.client')
            ->setDescription('skautIS ' . $query->fname)
            ->setStartTimestamp($endTimestamp - $query->time);

        $span = $parent->startChild($context);
        if ($query->hasFailed()) {
            $span->setStatus(SpanStatus::internalError());
        }
        $span->finish($endTimestamp);
    }
}
