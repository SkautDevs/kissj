<?php

declare(strict_types=1);

namespace Tests\Functional;

use kissj\Application\DateTimeUtils;
use kissj\Command\UpdatePaymentsCommand;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Event\EventScope;
use kissj\Payment\PaymentResult;
use kissj\Payment\PaymentService;
use kissj\Translation\CurrentTranslator;
use Monolog\Level;
use Monolog\LogRecord;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\AppTestCase;

class UpdatePaymentsCommandEventIsolationTest extends AppTestCase
{
    public function testFailingEventDoesNotStopTheOthers(): void
    {
        $app = $this->getTestApp();
        $eventRepository = $this->getService($app, EventRepository::class);
        $firstEvent = $this->getTestSlugEvent($eventRepository);
        $secondEvent = $this->getSmallTestEvent($eventRepository);

        foreach ([$firstEvent, $secondEvent] as $event) {
            $event->automaticPaymentPairing = true;
            $event->startRegistration = DateTimeUtils::getDateTime('2000-01-01');
            $event->endDay = DateTimeUtils::getDateTime('2099-01-01');
            $eventRepository->persist($event);
        }

        $calledEventIds = [];
        $paymentService = self::createStub(PaymentService::class);
        $paymentService->method('updatePayments')->willReturnCallback(
            function (Event $event) use (&$calledEventIds): PaymentResult {
                $calledEventIds[] = $event->id;
                if (count($calledEventIds) === 1) {
                    throw new RuntimeException('bank exploded');
                }

                return PaymentResult::withMessages([]);
            },
        );

        $this->expectLog(Level::Error, 'Payment update failed for an event');

        $command = new UpdatePaymentsCommand(
            $paymentService,
            $eventRepository,
            $this->getService($app, EventScope::class),
            $this->getService($app, CurrentTranslator::class),
            $this->getService($app, LoggerInterface::class),
        );
        $exitCode = (new CommandTester($command))->execute([]);

        self::assertSame(0, $exitCode);
        self::assertGreaterThan(1, count($calledEventIds));
        self::assertContains($firstEvent->id, $calledEventIds);
        self::assertContains($secondEvent->id, $calledEventIds);

        $failureRecords = array_values(array_filter(
            $this->getTestLogHandler()->getRecords(),
            fn (LogRecord $record): bool => $record->message === 'Payment update failed for an event',
        ));
        self::assertCount(1, $failureRecords);
        self::assertSame($calledEventIds[0], $failureRecords[0]->context['eventId']);
        self::assertInstanceOf(RuntimeException::class, $failureRecords[0]->context['exception']);
    }
}
