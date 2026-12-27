<?php

declare(strict_types=1);

namespace kissj\Payment;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use h4kuna\Fio\Exceptions\QueueLimit;
use h4kuna\Fio\Exceptions\ServiceUnavailable;
use kissj\Application\DateTimeUtils;
use kissj\Authorization\RefusalException;
use kissj\BankPayment\BankPayment;
use kissj\BankPayment\BankPaymentRepository;
use kissj\BankPayment\BankServiceProvider;
use kissj\Event\Event;
use kissj\FlashMessages\MessageSeverity;
use kissj\Mailer\Mailer;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\Patrol\PatrolLeader;
use kissj\Participant\TechnicalTeam\TechnicalTeamLeader;
use kissj\Participant\Troop\TroopLeader;
use kissj\Telemetry\MetricName;
use kissj\Telemetry\Metrics;
use kissj\User\UserService;
use Psr\Log\LoggerInterface;

class PaymentService
{
    public function __construct(
        private readonly BankServiceProvider $bankServiceProvider,
        private readonly BankPaymentRepository $bankPaymentRepository,
        private readonly PaymentRepository $paymentRepository,
        private readonly ParticipantRepository $participantRepository,
        private readonly UserService $userService,
        private readonly Mailer $mailer,
        private readonly LoggerInterface $logger,
        private readonly Metrics $metrics,
    ) {
    }

    public function createAndPersistNewEventPayment(Participant $participant): Payment
    {
        $event = $participant->getUserButNotNull()->event;

        $payment =  $this->createNewPayment($participant, $event, $event->defaultPrice);
        $payment = $event->getEventType()->transformPaymentPrice($payment, $participant);
        $this->paymentRepository->persist($payment);

        return $payment;
    }

    public function createAndPersistNewCustomPayment(Participant $participant, int $price, string $purpouse): Payment
    {
        $event = $participant->getUserButNotNull()->event;
        $payment =  $this->createNewPayment($participant, $event, $price, $purpouse);

        $this->paymentRepository->persist($payment);

        return $payment;
    }

    public function createAndPersistNewOrderPayment(
        Participant $payer,
        int $price,
        string $purpose,
        DateTimeImmutable $due,
    ): Payment {
        $payment = $this->createNewPayment($payer, $payer->getUserButNotNull()->event, $price, $purpose);
        $payment->kind = PaymentKind::Order;
        $payment->due = $due;
        $this->paymentRepository->persist($payment);

        return $payment;
    }

    private function createNewPayment(
        Participant $participant,
        Event $event,
        int $price,
        string $purpouse = Payment::PURPOSE_EVENT_FEE,
    ): Payment {
        $payment = new Payment();
        $payment->participant = $participant;
        $payment->variableSymbol = $this->getNewVariableNumber($event);
        $payment->constantSymbol = $event->constantSymbol;
        $payment->price = (string)$price;
        $payment->currency = $event->currency;
        $payment->status = PaymentStatus::Waiting;
        $payment->purpose = $purpouse;
        $payment->accountNumber = $event->accountNumber;
        $payment->iban = $event->iban;
        $payment->swift = $event->swift;
        $payment->due = $this->calculatePaymentDueDate(DateTimeUtils::getDateTime(), $event->startDay);
        $payment->note = $this->composeNote($participant, $event);

        return $payment;
    }

    public function cancelPayment(Payment $payment, PaymentSource $source = PaymentSource::Unknown): void
    {
        if ($payment->status === PaymentStatus::Canceled) {
            throw new RefusalException(PaymentRefusal::AlreadyCancelled);
        }

        if ($payment->status !== PaymentStatus::Waiting) {
            throw new RefusalException(PaymentRefusal::NotWaiting);
        }

        if ($this->cancelWaitingPayment($payment, $source) === false) {
            throw new RefusalException(PaymentRefusal::NotWaiting);
        }
    }

    public function cancelWaitingPayment(Payment $payment, PaymentSource $source): bool
    {
        $isClaimed = $this->paymentRepository->claimStatusChange(
            $payment,
            PaymentStatus::Waiting,
            PaymentStatus::Canceled,
        );
        if ($isClaimed === false) {
            return false;
        }

        $this->paymentRepository->persist($payment);
        $this->metrics->count(MetricName::PaymentsCancelled, 1, ['source' => $source->value]);

        return true;
    }

    public function cancelDuePayments(Event $event, int $limit = 5): PaymentResult
    {
        $duePayments = $this->paymentRepository->getDuePayments($event);
        $singleDuePayments = array_filter(
            $duePayments,
            fn (Payment $payment) => count($payment->participant->getRegistrationPayments()) === 1,
        );
        $deniedPaymentsCount = 0;

        foreach (array_slice($singleDuePayments, 0, $limit) as $payment) {
            $this->cancelPayment($payment, PaymentSource::AutoDue);

            $this->userService->setUserOpen($payment->participant->getUserButNotNull());
            $this->mailer->sendDuePaymentDenied($payment->participant);
            $this->logger->info('Payment was automatically denied because payment due', ['paymentId' => $payment->id]);
            $deniedPaymentsCount++;
        }

        return PaymentResult::withMessages([
            new PaymentResultMessage(
                MessageSeverity::Info,
                'flash.info.duePaymentDenied',
                ['%count%' => (string)$deniedPaymentsCount],
            ),
        ]);
    }

    public function confirmPayment(Payment $payment, PaymentSource $source = PaymentSource::Unknown): PaymentResult
    {
        if ($payment->status === PaymentStatus::Paid) {
            throw new RefusalException(PaymentRefusal::AlreadyPaid);
        }

        if ($payment->status !== PaymentStatus::Waiting) {
            throw new RefusalException(PaymentRefusal::NotWaiting);
        }

        $now = DateTimeUtils::getDateTime();
        $this->paymentRepository->transactional(function () use ($payment, $now): void {
            $isClaimed = $this->paymentRepository->claimStatusChange(
                $payment,
                PaymentStatus::Waiting,
                PaymentStatus::Paid,
            );
            if ($isClaimed === false) {
                throw new RefusalException(PaymentRefusal::NotWaiting);
            }

            $payment->paidAt = $now;
            $this->paymentRepository->persist($payment);
        });
        $this->metrics->count(MetricName::PaymentsConfirmed, 1, ['source' => $source->value]);

        if ($payment->isForOrder()) {
            return PaymentResult::success($payment, 'flash.success.confirmOrderPayment');
        }

        $participant = $payment->participant;
        if ($this->paymentRepository->countWaitingPayments($participant) > 0) {
            $this->mailer->sendPaidPartially($participant);

            return new PaymentResult($payment, [
                new PaymentResultMessage(MessageSeverity::Info, 'flash.info.confirmPaymentPartial'),
            ]);
        }

        $this->markParticipantPaid($participant, $now);
        $this->mailer->sendRegistrationPaid($participant);

        return PaymentResult::success($payment, 'flash.success.confirmPayment');
    }

    public function markParticipantPaid(Participant $participant, DateTimeImmutable $paidAt): void
    {
        $this->setParticipantPaidWithTime($participant, $paidAt);

        if ($participant instanceof TroopLeader) {
            foreach ($participant->troopParticipants as $tp) {
                $this->setParticipantPaidWithTime($tp, $paidAt);
            }
        }
    }

    private function setParticipantPaidWithTime(Participant $participant, DateTimeImmutable $now): void
    {
        $this->userService->setUserPaid($participant->getUserButNotNull());

        $participant->registrationPayDate = $now;
        $this->participantRepository->persist($participant);
    }

    /**
     * plan - firstly it looks, if they are any payments downloaded from bank to pair with our generated payments
     * if not, download fresh data from bank and then vvv
     * pair few of them (few because of mailing and processing time)
     */
    public function updatePayments(Event $event, int $limit = 10): PaymentResult
    {
        $freshBankPayments = $this->bankPaymentRepository->getBankPaymentsOrderedWithStatus(
            $event,
            BankPayment::STATUS_FRESH,
        );

        if ($freshBankPayments === []) {
            try {
                $newPaymentsCount = $this->bankServiceProvider->provideBankService($event->bankSlug)
                    ->getAndSafeFreshPaymentsFromBank($event);

                if ($newPaymentsCount > 0) {
                    return PaymentResult::withMessages([
                        new PaymentResultMessage(
                            MessageSeverity::Info,
                            'flash.info.newPayments',
                            ['%count%' => (string)$newPaymentsCount],
                        ),
                    ]);
                }

                return PaymentResult::withMessages([
                    new PaymentResultMessage(MessageSeverity::Info, 'flash.info.noNewPayments'),
                ]);
            } catch (ServiceUnavailable | QueueLimit $e) {
                $this->logger->warning('Failed to fetch data from bank', ['eventId' => $event->id, 'exception' => $e]);
                $this->metrics->count(MetricName::PaymentsBankFetchFailed, 1);

                return PaymentResult::withMessages([
                    new PaymentResultMessage(MessageSeverity::Error, 'flash.error.fioConnectionFailed'),
                ]);
            }
        }

        // TODO make more atomic - set "processing" status or something
        $participantKeydPayments = $this->paymentRepository->getWaitingPaymentsKeydByVariableSymbols($event);
        $counterNewPaid = 0;
        $counterUnknownPayment = 0;

        /** @var BankPayment $bankPayment */
        foreach (array_slice($freshBankPayments, 0, $limit) as $bankPayment) {
            if (array_key_exists($bankPayment->variableSymbol ?? '', $participantKeydPayments)) {
                $payment = $participantKeydPayments[$bankPayment->variableSymbol ?? ''];
                $paymentCurrency = Payment::normalizeCurrency($payment->currency);
                $bankCurrency = Payment::normalizeCurrency($bankPayment->currency);
                if (
                    $payment->price === $bankPayment->price
                    && $paymentCurrency !== null
                    && $paymentCurrency === $bankCurrency
                ) {
                    // match!
                    $this->confirmPayment($payment, PaymentSource::AutoBankMatch);
                    unset($participantKeydPayments[$bankPayment->variableSymbol ?? '']);
                    $this->metrics->count(MetricName::PaymentsMatched, 1);
                    $this->logger->info('Payment automatically set to new status', [
                        'paymentId' => $payment->id,
                        'status' => $payment->status->value,
                    ]);

                    $bankPayment->status = BankPayment::STATUS_PAIRED;
                    $counterNewPaid++;
                } else {
                    if ($payment->price === $bankPayment->price) {
                        $this->logger->warning(
                            'Payment matches variable symbol and price, but not currency, left for manual pairing',
                            [
                                'paymentId' => $payment->id,
                                'paymentCurrency' => $payment->currency,
                                'bankCurrency' => $bankPayment->currency,
                            ],
                        );
                    }

                    // matching VS, not matching price or currency
                    $bankPayment->status = BankPayment::STATUS_UNKNOWN;
                    $counterUnknownPayment++;
                }
            } else {
                // found no payment of this VS
                $bankPayment->status = BankPayment::STATUS_UNKNOWN;
                $counterUnknownPayment++;
            }

            $this->bankPaymentRepository->persist($bankPayment);
        }

        $messages = [];
        if ($counterNewPaid > 0) {
            $messages[] = new PaymentResultMessage(
                MessageSeverity::Success,
                'flash.success.adminPairedPayments',
                ['%count%' => (string)$counterNewPaid],
            );
        }

        if ($counterUnknownPayment > 0) {
            $messages[] = new PaymentResultMessage(
                MessageSeverity::Info,
                'flash.info.adminPaymentsUnrecognized',
                ['%count%' => (string)$counterUnknownPayment],
            );
        }

        return PaymentResult::withMessages($messages);
    }

    public function getNewVariableNumber(Event $event): string
    {
        do {
            $variableNumber = $this->generateVariableNumber($event->prefixVariableSymbol);
        } while ($this->paymentRepository->isVariableNumberExisting($variableNumber));

        return $variableNumber;
    }

    protected function generateVariableNumber(?int $prefix): string
    {
        if ($prefix === null) {
            return str_pad((string)random_int(0, 9_999_999_999), 10, '0', STR_PAD_LEFT);
        }

        $prefixLength = strlen((string)$prefix);
        if ($prefixLength > 5) {
            throw new \RuntimeException('prefix is too long: ' . $prefix);
        }

        $variableNumber = (string)$prefix;
        for ($i = 0; $i < 10 - $prefixLength; $i++) {
            $variableNumber .= random_int(0, 9);
        }

        return $variableNumber;
    }

    public function calculatePaymentDueDate(
        DateTimeImmutable $dateFrom,
        DateTimeInterface $eventStartDate,
    ): DateTimeImmutable {
        $datePlus14days = $dateFrom->add(DateInterval::createFromDateString('14 days'));

        return $datePlus14days < $eventStartDate
            ? $datePlus14days
            : DateTimeImmutable::createFromInterface($eventStartDate);
    }

    // TroopLeader intentionally excluded: troop name is not needed in payment note
    private function composeNote(Participant $participant, Event $event): string
    {
        if ($participant instanceof PatrolLeader) {
            return $event->slug . ' ' . ($participant->patrolName ?? '') . ' ' . $participant->getFullName();
        }

        if ($participant instanceof TechnicalTeamLeader) {
            return $event->slug . ' ' . ($participant->technicalTeamName ?? '') . ' ' . $participant->getFullName();
        }

        return $event->slug . ' ' . $participant->getFullName();
    }

    public function setBankPaymentPaired(int $paymentId, Event $event): BankPayment
    {
        $bankPayment = $this->bankPaymentRepository->getById($paymentId, $event);
        $bankPayment->status = BankPayment::STATUS_PAIRED;
        $this->bankPaymentRepository->persist($bankPayment);
        $this->metrics->count(MetricName::PaymentsMarkedPaired, 1);

        return $bankPayment;
    }

    public function setBankPaymentUnrelated(int $paymentId, Event $event): BankPayment
    {
        $bankPayment = $this->bankPaymentRepository->getById($paymentId, $event);
        $bankPayment->status = BankPayment::STATUS_UNRELATED;
        $this->bankPaymentRepository->persist($bankPayment);
        $this->metrics->count(MetricName::PaymentsMarkedUnrelated, 1);

        return $bankPayment;
    }
}
