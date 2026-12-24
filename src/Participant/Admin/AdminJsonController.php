<?php

declare(strict_types=1);

namespace kissj\Participant\Admin;

use kissj\AbstractController;
use kissj\Authorization\AllowContingentAdmins;
use kissj\Authorization\AllowIstAdmin;
use kissj\Event\Event;
use kissj\FlashMessages\MessageSeverity;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantService;
use kissj\Payment\DTO\PaymentConfirmationDTO;
use kissj\Payment\PaymentRepository;
use kissj\Payment\PaymentResultMessage;
use kissj\Payment\PaymentService;
use kissj\Payment\PaymentSource;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use stdClass;

class AdminJsonController extends AbstractController
{
    public function __construct(
        private readonly ParticipantService $participantService,
        private readonly ParticipantRepository $participantRepository,
        private readonly PaymentService $paymentService,
        private readonly PaymentRepository $paymentRepository,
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

        return $this->successfulJsonResponse($response);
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

        $notices = array_filter(
            $result->messages,
            fn (PaymentResultMessage $message): bool => $message->severity !== MessageSeverity::Success,
        );

        return $this->getResponseWithJson($response, new PaymentConfirmationDTO(array_values(array_map(
            fn (PaymentResultMessage $message): string => $this->translator->trans(
                $message->translationKey,
                $message->translationParams,
            ),
            $notices,
        ))));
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

    private function successfulJsonResponse(Response $response): Response
    {
        return $this->getResponseWithJson($response, new stdClass());
    }
}
