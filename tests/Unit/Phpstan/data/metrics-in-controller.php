<?php

declare(strict_types=1);

namespace Fixture\Phpstan {
    use ArrayObject;
    use kissj\AbstractController;
    use kissj\Telemetry\MetricName;
    use kissj\Telemetry\Metrics;

    class ControllerCountingMetric extends AbstractController
    {
        public function count(Metrics $metrics): void
        {
            $metrics->count(MetricName::PaymentsPriceChanged);
        }
    }

    class ControllerHoldingMetrics extends AbstractController
    {
        public function __construct(private Metrics $metrics)
        {
        }

        public function present(): void
        {
            $this->metrics->count(MetricName::PaymentsPriceChanged);
        }
    }

    class ControllerCountingCountable extends AbstractController
    {
        public function count(): int
        {
            $items = new ArrayObject([1, 2]);

            return $items->count();
        }
    }

    class ServiceCountingMetric
    {
        public function __construct(private Metrics $metrics)
        {
        }

        public function count(): void
        {
            $this->metrics->count(MetricName::PaymentsPriceChanged);
        }
    }
}
