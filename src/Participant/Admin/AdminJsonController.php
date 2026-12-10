<?php

declare(strict_types=1);

namespace kissj\Participant\Admin;

use kissj\AbstractController;
use kissj\Application\JsonWarningDTO;
use kissj\Authorization\AllowContingentAdmins;
use kissj\Authorization\AllowIstAdmin;
use kissj\Authorization\RefusalException;
use kissj\Event\Event;
use kissj\FlashMessages\MessageSeverity;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantService;
use kissj\Payment\PaymentRepository;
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
    ) {
    }

    #[AllowContingentAdmins]
    public function approveParticipant(
        Response $response,
        Event $event,
        int $participantId,
    ): Response {
        $participant = $this->participantRepository->getParticipantById($participantId, $event);

        try {
            $this->participantService->approveRegistration($participant);
        } catch (RefusalException $e) {
            return $this->warningJsonResponse($response, $e->refusal->reason->translationKey());
        }

        return $this->successfulJsonResponse($response);
    }

    #[AllowContingentAdmins]
    public function confirmPayment(
        Response $response,
        Event $event,
        int $paymentId,
    ): Response {
        $payment = $this->paymentRepository->getById($paymentId, $event);

        try {
            $result = $this->paymentService->confirmPayment($payment, PaymentSource::ManualAdminApi);
        } catch (\RuntimeException) {
            return $this->warningJsonResponse($response, 'flash.warning.paymentNotWaiting');
        }

        foreach ($result->messages as $message) {
            if ($message->severity === MessageSeverity::Warning) {
                return $this->warningJsonResponse($response, $message->translationKey);
            }
        }

        $this->logger->info('Payment manually confirmed as paid', ['paymentId' => $paymentId]);

        return $this->successfulJsonResponse($response);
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
        return $this->getResponseWithJson($response, new \stdClass());
    }

    private function warningJsonResponse(Response $response, string $translationKey): Response
    {
        return $this->getResponseWithJson(
            $response,
            new JsonWarningDTO($translationKey, $this->translator->trans($translationKey)),
            409,
        );
    }
}
