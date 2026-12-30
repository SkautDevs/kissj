<?php

declare(strict_types=1);

namespace kissj\Participant\Admin;

use kissj\AbstractController;
use kissj\Authorization\AllowContingentAdmins;
use kissj\Authorization\AllowIstAdmin;
use kissj\Event\Event;
use kissj\FlashMessages\MessageSeverity;
use kissj\Mailer\FailedEmails;
use kissj\Participant\DTO\AdminActionNoticesDTO;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantService;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentResultMessage;
use kissj\Payment\PaymentService;
use kissj\Payment\PaymentSource;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class AdminJsonController extends AbstractController
{
    public function __construct(
        private readonly ParticipantService $participantService,
        private readonly ParticipantRepository $participantRepository,
        private readonly PaymentService $paymentService,
        private readonly PaymentRepository $paymentRepository,
        private readonly FailedEmails $failedEmails,
    ) {
    }

    #[AllowContingentAdmins]
    public function approveParticipant(
        Response $response,
        Event $event,
        int $participantId,
    ): Response {
        $participant = $this->participantRepository->getParticipantById($participantId, $event);

        $this->participantService->approveRegistration($participant);

        return $this->getResponseWithJson($response, new AdminActionNoticesDTO($this->getFailedEmailNotices()));
    }

    #[AllowContingentAdmins]
    public function confirmPayment(
        Response $response,
        Event $event,
        int $paymentId,
    ): Response {
        $payment = $this->paymentRepository->getById($paymentId, $event);

        $result = $this->paymentService->confirmPayment($payment, PaymentSource::ManualAdminApi);
        $this->logger->info('Payment manually confirmed as paid', ['paymentId' => $paymentId]);

        $notices = array_values(array_filter(
            $result->messages,
            fn (PaymentResultMessage $message): bool => $message->severity !== MessageSeverity::Success,
        ));

        return $this->getResponseWithJson($response, new AdminActionNoticesDTO([
            ...array_map(
                fn (PaymentResultMessage $message): string => $this->translator->trans(
                    $message->translationKey,
                    $message->translationParams,
                ),
                $notices,
            ),
            ...$this->getFailedEmailNotices(),
        ]));
    }

    #[AllowIstAdmin]
    #[AllowContingentAdmins]
    public function changeAdminNote(
        Request $request,
        Response $response,
        Event $event,
        int $participantId,
    ): Response {
        $participant = $this->participantRepository->getParticipantById($participantId, $event);

        $this->participantService->setAdminNote(
            $participant,
            $this->getParameterFromBody($request, 'adminNote'),
        );

        return $this->getResponseWithJson($response, new AdminNoteDTO($participant->adminNote));
    }

    /**
     * @return list<string>
     */
    private function getFailedEmailNotices(): array
    {
        if ($this->failedEmails->isEmpty()) {
            return [];
        }

        return [$this->translator->trans('flash.warning.emailNotSent')];
    }
}
