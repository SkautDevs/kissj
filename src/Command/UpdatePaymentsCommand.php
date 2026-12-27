<?php

declare(strict_types=1);

namespace kissj\Command;

use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Event\EventRepository;
use kissj\Event\EventScope;
use kissj\FlashMessages\MessageSeverity;
use kissj\Order\OrderService;
use kissj\Order\ParticipantOrderRepository;
use kissj\Payment\PaymentResultMessage;
use kissj\Payment\PaymentService;
use kissj\Translation\CurrentTranslator;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(
    name: 'app:update-payments',
    description: 'Update all payments for active autopayments on events and expire unpaid orders',
)]
class UpdatePaymentsCommand extends Command
{
    public function __construct(
        private readonly PaymentService $paymentService,
        private readonly OrderService $orderService,
        private readonly ParticipantOrderRepository $participantOrderRepository,
        private readonly EventRepository $eventRepository,
        private readonly EventScope $eventScope,
        private readonly CurrentTranslator $translator,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    public function execute(InputInterface $input, OutputInterface $output): int
    {
        $events = $this->eventRepository->findActiveAutopaymentsOnEvents();
        $output->writeln('Updating payments for ' . count($events) . ' events...');

        $notUpdatedEventIds = [];
        foreach ($events as $event) {
            try {
                if ($this->updateEventPayments($event, $output) === false) {
                    $notUpdatedEventIds[] = $event->id;
                }
            } catch (Throwable $e) {
                $notUpdatedEventIds[] = $event->id;
                $this->logger->error(
                    'Payment update failed for an event',
                    ['eventId' => $event->id, 'exception' => $e],
                );
                $output->writeln(sprintf('[error] payment update failed for event %s', $event->slug));
            }
        }

        $this->expireOrders($notUpdatedEventIds, $output);

        return Command::SUCCESS;
    }

    private function updateEventPayments(Event $event, OutputInterface $output): bool
    {
        $this->applyEvent($event);

        $result = $this->paymentService->updatePayments($event);
        foreach ($result->messages as $message) {
            $output->writeln(sprintf('[%s] %s', $message->severity->value, $message->translationKey));
        }

        return array_any(
            $result->messages,
            static fn (PaymentResultMessage $message): bool => $message->severity === MessageSeverity::Error,
        ) === false;
    }

    /**
     * @param list<int> $notUpdatedEventIds
     */
    private function expireOrders(array $notUpdatedEventIds, OutputInterface $output): void
    {
        $events = $this->eventRepository->findByIds(
            $this->participantOrderRepository->findEventIdsWithLiveWaiting(),
        );
        $output->writeln('Expiring unpaid orders for ' . count($events) . ' events...');

        foreach ($events as $event) {
            if (in_array($event->id, $notUpdatedEventIds, true)) {
                $this->logger->info(
                    'Skipped order expiry, payments of the event were not updated',
                    ['eventId' => $event->id],
                );
                $output->writeln(sprintf(
                    '[info] order expiry skipped for event %s, payments were not updated',
                    $event->slug,
                ));

                continue;
            }

            try {
                $this->applyEvent($event);
                $expiredCount = $this->orderService->expireDue($event, DateTimeUtils::getDateTime());
                $output->writeln(sprintf('[info] %d orders expired for event %s', $expiredCount, $event->slug));
            } catch (Throwable $e) {
                $this->logger->error(
                    'Order expiry failed for an event',
                    ['eventId' => $event->id, 'exception' => $e],
                );
                $output->writeln(sprintf('[error] order expiry failed for event %s', $event->slug));
            }
        }
    }

    private function applyEvent(Event $event): void
    {
        $this->eventScope->apply(
            $event,
            // ugly hack, but it is complicated to get RouterCollector in command
            sprintf('https://kissj.net/%s', $event->slug), // production address
        );

        // No Accept-Language to negotiate in CLI - use the event's primary language.
        $languages = array_keys($event->getEventType()->getLanguages());
        if ($languages !== []) {
            $this->translator->setLocale($languages[0]);
        }
    }
}
