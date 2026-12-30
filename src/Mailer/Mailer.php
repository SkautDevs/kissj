<?php

declare(strict_types=1);

namespace kissj\Mailer;

use kissj\Event\Event;
use kissj\Event\EventType\Cej\EventTypeCej;
use kissj\Order\OrderReleaseCause;
use kissj\Order\ParticipantOrder;
use kissj\Order\ReleasedOrder;
use kissj\Participant\Gender;
use kissj\Participant\EntryCodeVisibility;
use kissj\Participant\Participant;
use kissj\Payment\Payment;
use kissj\Payment\QrCodeService;
use kissj\Telemetry\MetricName;
use kissj\Telemetry\Metrics;
use kissj\User\User;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\InvalidArgumentException as MailerInvalidArgumentException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Exception\InvalidArgumentException;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

readonly class Mailer
{
    public function __construct(
        private MailerInterface $mailer,
        private MailerSettings $settings,
        private QrCodeService $qrCodeService,
        private TranslatorInterface $translator,
        private FailedEmails $failedEmails,
        private LoggerInterface $logger,
        private Metrics $metrics,
        private EntryCodeVisibility $entryCodeVisibility,
    ) {
    }

    public function sendLoginToken(User $user, string $link): void
    {
        $this->sendMailStrictly(
            new Address($user->email),
            $this->translator->trans('email.login-token.subject'),
            'login-token',
            [
                'link' => $link,
            ],
        );
    }

    public function sendRegistrationClosed(User $user, Participant $participant): void
    {
        $this->sendMailFromTemplate(
            $user->email,
            $this->translator->trans('email.closed.subject'),
            'closed',
            participant: $participant,
        );
    }

    public function sendDeniedRegistration(Participant $participant, string $reason): void
    {
        $user = $participant->getUserButNotNull();
        $this->sendMailFromTemplate(
            $user->email,
            $this->translator->trans('email.denial.subject'),
            'denial',
            [
                'reason' => $reason,
            ],
            participant: $participant,
        );
    }

    public function sendRegistrationApprovedWithPayment(
        Participant $participant,
        Payment $payment,
    ): void {
        if ($participant->contingent === EventTypeCej::CONTINGENT_EUROPEAN) {
            $this->sendRegistrationApprovedWithoutPayment($participant);
        } else {
            $this->sendMailWithPayment($participant, $payment, 'payment-info');
        }
    }

    public function sendRegistrationApprovedWithNonFirstPayment(
        Participant $participant,
        Payment $payment,
    ): void {
        $this->sendMailWithPayment($participant, $payment, 'payment-nonfirst-info');
    }

    /**
     * @param array<string, mixed> $extraParameters
     */
    private function sendMailWithPayment(
        Participant $participant,
        Payment $payment,
        string $templateName,
        array $extraParameters = [],
        ?string $subject = null,
    ): void {
        $qrCode = fopen(
            $this->qrCodeService->generateQrBase64FromString($payment->getQrPaymentString()),
            'rb',
        );
        $embeds = [];
        if ($qrCode !== false) {
            $embeds = [
                new EmbedDTO('qr_payment', $qrCode, 'image/png'),
            ];
        }
        $user = $participant->getUserButNotNull();

        $eventType = $user->event->getEventType();
        $this->sendMailFromTemplate(
            $user->email,
            $subject ?? $this->translator->trans('email.payment-info.subject'),
            $templateName,
            array_merge([
                'participant' => $participant,
                'payment' => $payment,
                'showIban' => $eventType->showIban(),
                'showPaymentQrCode' => $eventType->showPaymentQrCode($participant),
            ], $extraParameters),
            $embeds,
            participant: $participant,
        );
    }

    public function sendRegistrationApprovedWithoutPayment(Participant $participant): void
    {
        $user = $participant->getUserButNotNull();
        $this->sendMailFromTemplate(
            $user->email,
            $this->translator->trans('email.payment-info.subject'),
            'payment-info-contingents',
            participant: $participant,
        );
    }

    public function sendCancelledPayment(Participant $participant, string $reason): void
    {
        $user = $participant->getUserButNotNull();
        $this->sendMailFromTemplate(
            $user->email,
            $this->translator->trans('email.cancel-payment.subject'),
            'cancel-payment',
            [
                'reason' => $reason,
            ],
            participant: $participant,
        );
    }

    public function sendOrderPaymentCancelled(ParticipantOrder $order, string $reason): void
    {
        $participant = $order->participant;
        $this->sendMailFromTemplate(
            $participant->getUserButNotNull()->email,
            $this->translator->trans('email.order-payment-cancelled.subject'),
            'order-payment-cancelled',
            [
                'order' => $order,
                'reason' => $reason,
            ],
            participant: $participant,
        );
    }

    public function sendOrderPlaced(ParticipantOrder $order): void
    {
        $payment = $order->payment;
        $this->sendMailWithPayment(
            $order->participant,
            $payment,
            'order-placed',
            ['order' => $order],
            $this->translator->trans('email.order-placed.subject', ['%date%' => $payment->due->format('d. m. Y')]),
        );
    }

    public function sendOrderExpired(ParticipantOrder $order): void
    {
        $participant = $order->participant;
        $this->sendMailFromTemplate(
            $participant->getUserButNotNull()->email,
            $this->translator->trans('email.order-expired.subject'),
            'order-expired',
            [
                'order' => $order,
            ],
            participant: $participant,
        );
    }

    public function sendOrderReleased(ReleasedOrder $releasedOrder, OrderReleaseCause $cause): void
    {
        $order = $releasedOrder->order;
        $participant = $order->participant;
        $this->sendMailFromTemplate(
            $participant->getUserButNotNull()->email,
            $this->translator->trans('email.order-released.subject'),
            'order-released',
            [
                'order' => $order,
                'causeKey' => $cause->translationKey($order->getMemberNames() !== []),
                'statusBefore' => $releasedOrder->statusBefore->value,
            ],
            participant: $participant,
        );
    }

    public function sendReturnedToApproval(Participant $participant, string $reason): void
    {
        $this->sendMailFromTemplate(
            $participant->getUserButNotNull()->email,
            $this->translator->trans('email.returned-to-approval.subject'),
            'returned-to-approval',
            [
                'reason' => $reason,
            ],
            participant: $participant,
        );
    }

    public function sendPaymentPriceChanged(Participant $participant, Payment $payment, string $reason): void
    {
        $this->sendMailWithPayment(
            $participant,
            $payment,
            'payment-price-changed',
            ['reason' => $reason],
            $this->translator->trans('email.payment-price-changed.subject'),
        );
    }

    public function sendPaidPartially(Participant $participant): void
    {
        $user = $participant->getUserButNotNull();

        $this->sendMailFromTemplate(
            $user->email,
            $this->translator->trans('email.payment-successful-pay-more.subject'),
            'payment-successful-pay-more',
            participant: $participant,
        );
    }

    public function sendRegistrationPaid(Participant $participant): void
    {
        $user = $participant->getUserButNotNull();

        $this->sendMailFromTemplate(
            $user->email,
            $this->translator->trans('email.payment-successful.subject'),
            'payment-successful',
            [
                'textPrefix' => $user->event->getEventType()->getPaidMailTranslationPrefix($participant),
                'isEntryCodeShown' => $this->entryCodeVisibility->isShownTo($participant),
            ],
            embeds: $this->getEmbeddedQr($participant),
            participant: $participant,
        );
    }

    public function sendRegistrationApprovedNoPayment(Participant $participant): void
    {
        $user = $participant->getUserButNotNull();
        $this->sendMailFromTemplate(
            $user->email,
            $this->translator->trans('email.approved-without-payment.subject'),
            'approved-without-payment',
            [
                'participant' => $participant,
                'isEntryCodeShown' => $this->entryCodeVisibility->isShownTo($participant),
            ],
            $this->getEmbeddedQr($participant),
            participant: $participant,
        );
    }

    public function sendTroopParticipantRegistrationFinished(Participant $participant): void
    {
        $user = $participant->getUserButNotNull();
        $this->sendMailFromTemplate(
            $user->email,
            $this->translator->trans('email.finished-tp.subject'),
            'finished-tp',
            [
                'participant' => $participant,
            ],
            participant: $participant,
        );
    }

    public function sendPaymentTransferedFromYou(Participant $participant): void
    {
        $this->sendMailFromTemplate(
            $participant->getUserButNotNull()->email,
            $this->translator->trans('email.payment-transfered-from-you.subject'),
            'payment-transfered-from-you',
            participant: $participant,
        );
    }

    public function sendPaymentTransferedToYou(Participant $participant): void
    {
        $this->sendMailFromTemplate(
            $participant->getUserButNotNull()->email,
            $this->translator->trans('email.payment-transfered-to-you.subject'),
            'payment-transfered-to-you',
            [
                'isEntryCodeShown' => $this->entryCodeVisibility->isShownTo($participant),
            ],
            embeds: $this->getEmbeddedQr($participant),
            participant: $participant,
        );
    }

    public function sendDuePaymentDenied(Participant $participant): void
    {
        $user = $participant->getUserButNotNull();
        $this->sendMailFromTemplate(
            $user->email,
            $this->translator->trans('email.due-payment-denied.subject'),
            'cancel-payment',
            [
                'reason' => $this->translator->trans('email.due-payment-denied.reason'),
            ],
            participant: $participant,
        );
    }

    /**
     * @param array<string, mixed> $parameters
     * @param list<EmbedDTO> $embeds
     * @param array<string, string> $attachments
     */
    private function sendMailFromTemplate(
        string $recipientEmail,
        string $subject,
        string $templateName,
        array $parameters = [],
        array $embeds = [],
        array $attachments = [],
        ?Participant $participant = null,
    ): void {
        try {
            $recipient = new Address($recipientEmail);
        } catch (RfcComplianceException | InvalidArgumentException $e) {
            $this->reportFailedEmail($recipientEmail, $templateName, $participant, 'address', $e);

            return;
        }

        try {
            $this->sendMailStrictly(
                $recipient,
                $subject,
                $templateName,
                $parameters,
                $embeds,
                $attachments,
                $participant,
            );
        } catch (TransportExceptionInterface $e) {
            $this->reportFailedEmail($recipientEmail, $templateName, $participant, 'transport', $e);
        } catch (MailerInvalidArgumentException $e) {
            if ($recipient->hasUnicodeLocalpart() === false) {
                throw $e;
            }

            $this->reportFailedEmail($recipientEmail, $templateName, $participant, 'address', $e);
        }
    }

    private function reportFailedEmail(
        string $recipientEmail,
        string $templateName,
        ?Participant $participant,
        string $cause,
        Throwable $exception,
    ): void {
        $this->logger->error('Failed to send an email', [
            'recipientEmail' => $recipientEmail,
            'templateName' => $templateName,
            'participantId' => $participant?->id,
            'exception' => $exception,
        ]);
        $this->metrics->count(MetricName::EmailsFailed, 1, ['template' => $templateName, 'cause' => $cause]);
        $this->failedEmails->add();
    }

    /**
     * @param array<string, mixed> $parameters
     * @param list<EmbedDTO> $embeds
     * @param array<string, string> $attachments
     */
    private function sendMailStrictly(
        Address $recipient,
        string $subject,
        string $templateName,
        array $parameters = [],
        array $embeds = [],
        array $attachments = [],
        ?Participant $participant = null,
    ): void {
        $event = $this->settings->getEvent();

        $email = new TemplatedEmail();
        $email->from(new Address($event->emailFrom, $event->emailFromName));
        $email->to($recipient);
        if ($event->emailBccFrom !== null) {
            $email->bcc(new Address($event->emailBccFrom, $event->emailFromName));
        }
        $email->subject($event->readableName . ' - ' . $subject);

        // add common headers to help with deliverability
        $email->getHeaders()->addTextHeader(
            'List-Unsubscribe',
            '<mailto:' . $this->settings->devMail . '>',
        )->addTextHeader(
            'Auto-Submitted',
            'auto-generated',
        )->addTextHeader(
            'X-Auto-Response-Suppress',
            'All',
        )->addMailboxListHeader(
            'Reply-To',
            [$event->contactEmail],
        );

        $email->htmlTemplate('emails/' . $templateName . '.twig');
        $email->context(array_merge($parameters, [
            'fullRegistrationLink' => $this->settings->getFullUrlLink(),
            'eventImageExists' => is_file(__DIR__ . '/../../public/' . $event->logoUrl),
            'eventEmailCss' => $this->getEventEmailCss($event),
            'genderSuffix' => $this->resolveGenderSuffix($participant),
        ]));
        array_map(fn (string $attachment) => $email->attach($attachment), $attachments);
        foreach ($embeds as $embed) {
            $email->embed($embed->resource, $embed->name, $embed->contentType);
        }

        $this->mailer->send($email);
        $this->metrics->count(MetricName::EmailsSent, 1, ['template' => $templateName]);

        $this->logger->info('Sent email', [
            'recipientEmail' => $recipient->getAddress(),
            'subject' => $subject,
            'templateName' => $templateName,
        ]);
    }

    private function getEventEmailCss(Event $event): string
    {
        $stylesheetName = $event->getEventType()->getEmailStylesheetNameWithoutLeadingSlash();

        return $stylesheetName === null ? '' : $this->loadPublicCss($stylesheetName);
    }

    private function loadPublicCss(string $filename): string
    {
        $path = __DIR__ . '/../../public/' . $filename;
        if (!is_file($path)) {
            $this->logger->error('Event email stylesheet is missing, sending mail without event styles', [
                'filename' => $filename,
            ]);

            return '';
        }

        $css = file_get_contents($path);
        // only reachable outside HTTP requests - inside them, it would be a 500
        if ($css === false) {
            $this->logger->error('Event email stylesheet is unreadable, sending mail without event styles', [
                'filename' => $filename,
            ]);

            return '';
        }

        return $css;
    }

    /**
     * @return list<EmbedDTO>
     */
    private function getEmbeddedQr(Participant $participant): array
    {
        if ($this->entryCodeVisibility->isShownTo($participant) === false) {
            return [];
        }

        $qrCode = fopen(
            $this->qrCodeService->generateQrBase64FromString($participant->getQrParticipantInfoString()),
            'rb',
        );

        $embeds = [];
        if ($qrCode !== false) {
            $embeds = [
                new EmbedDTO('qr_info', $qrCode, 'image/png'),
            ];
        }

        return $embeds;
    }

    private function resolveGenderSuffix(?Participant $participant): string
    {
        if ($participant === null || $participant->gender === null) {
            return '';
        }

        $gender = Gender::tryFrom($participant->gender);
        if ($gender === null) {
            $this->logger->warning('Participant has invalid gender value, falling back to gender-neutral email text', [
                'participantId' => $participant->id,
                'gender' => $participant->gender,
            ]);
            return '';
        }

        return $gender->toEmailSuffix();
    }
}
