<?php

declare(strict_types=1);

namespace kissj\Participant;

use Exception;
use kissj\AbstractController;
use kissj\Deal\ParticipantDeal;
use kissj\Device\DevicePairingService;
use kissj\Event\AbstractContentArbiter;
use kissj\Event\ContentArbiter\ContentArbiterItem;
use kissj\Event\EventType\EventType;
use kissj\Participant\Admin\PaymentTransferService;
use kissj\Participant\Patrol\PatrolLeader;
use kissj\Participant\Patrol\PatrolParticipant;
use kissj\Participant\Patrol\PatrolParticipantRepository;
use kissj\Participant\TechnicalTeam\TechnicalTeamLeader;
use kissj\Participant\TechnicalTeam\TechnicalTeamParticipant;
use kissj\Participant\TechnicalTeam\TechnicalTeamParticipantRepository;
use kissj\Participant\Troop\TroopLeader;
use kissj\Participant\Troop\TroopParticipant;
use kissj\Participant\Troop\TroopParticipantRepository;
use kissj\Deal\DealService;
use kissj\PdfGenerator\PdfGenerator;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeEnrolment;
use kissj\Programme\ProgrammeEnrolmentService;
use kissj\User\User;
use kissj\User\UserService;
use kissj\User\UserStatus;
use LogicException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use RuntimeException;
use Slim\Psr7\Stream;

class ParticipantController extends AbstractController
{
    public function __construct(
        private readonly ParticipantService $participantService,
        private readonly ParticipantFileService $participantFileService,
        private readonly ParticipantRepository $participantRepository,
        private readonly PatrolParticipantRepository $patrolParticipantRepository,
        private readonly TroopParticipantRepository $troopParticipantRepository,
        private readonly TechnicalTeamParticipantRepository $technicalTeamParticipantRepository,
        private readonly DealService $dealService,
        private readonly PdfGenerator $pdfGenerator,
        private readonly PaymentTransferService $paymentTransferService,
        private readonly ProgrammeEnrolmentService $programmeEnrolmentService,
        private readonly UserService $userService,
        private readonly DevicePairingService $devicePairingService,
    ) {
    }

    public function showDashboard(
        Request $request,
        Response $response,
        User $user,
        string $csrfName,
        string $csrfValue,
    ): Response {
        $participant = $this->participantRepository->getParticipantFromUser($user);

        if ($user->status === UserStatus::Open && $this->participantService->isParticipantOrEventFull($participant)) {
            $this->flashMessages->warning('flash.warning.fullRegistration');
        }

        $templateData = $this->getTemplateData($participant);
        $apiBaseUrl = $this->getPublicBaseUrl($request);
        $deals = $this->dealService->getOfferedDeals($participant, $apiBaseUrl);
        $templateData['deals'] = $deals;
        $templateData['trainingMissing'] = $this->dealService->isDealMissing($deals, EventType::SLUG_SFH);
        $templateData['memberDeals'] = $this->getMemberDeals($participant, $apiBaseUrl);
        $templateData['celebrate'] = ($request->getQueryParams()['celebrate'] ?? null) === '1';
        $templateData['minimalPpCount'] = $participant instanceof PatrolLeader
            ? $user->event->getMinimalPpCount($participant)
            : null;
        $templateData['maximalPpCount'] = $participant instanceof PatrolLeader
            ? $user->event->getMaximalPpCount($participant)
            : null;
        $templateData['groupSubcampLabelKey'] = $user->event->eventType->getSubcampLabelKey(
            $participant instanceof TroopParticipant || $participant instanceof PatrolParticipant
                ? $participant->getGroupSubcamp()
                : null,
        );
        $templateData['roleChangeOffered'] = $user->status === UserStatus::Open
            && count($this->userService->getSelectableRolesWithCurrent($user, $participant->getRoleOrFail())) > 1;
        $templateData['troopTieAllowed'] = $user->status->canTieToTroop();
        $devicePairingAvailable = $this->devicePairingService->isDeviceAccessAllowed($user);
        $templateData['devicePairingAvailable'] = $devicePairingAvailable;
        $templateData['eventAppUrl'] = $devicePairingAvailable
            ? $this->devicePairingService->eventAppUrl($user->event)
            : null;
        if ($devicePairingAvailable) {
            $templateData['connectedDevices'] = $this->devicePairingService->countConnectedDevices($participant);
        }
        $templateData['sections'] = $this->getDashboardSections($user->status);
        $templateData['csrfName'] = $csrfName;
        $templateData['csrfValue'] = $csrfValue;

        return $this->view->render(
            $response,
            'participant/dashboard.twig',
            $templateData,
        );
    }

    /**
     * @return list<DashboardSection>
     */
    private function getDashboardSections(UserStatus $status): array
    {
        return match ($status) {
            UserStatus::Open => [
                DashboardSection::Details,
                DashboardSection::DealsAndPairing,
                DashboardSection::Payment,
                DashboardSection::MyProgrammes,
            ],
            UserStatus::Cancelled => [
                DashboardSection::Details,
                DashboardSection::Payment,
            ],
            UserStatus::Approved => [
                DashboardSection::Payment,
                DashboardSection::DealsAndPairing,
                DashboardSection::Details,
                DashboardSection::MyProgrammes,
            ],
            UserStatus::Closed, UserStatus::Paid => [
                DashboardSection::DealsAndPairing,
                DashboardSection::Details,
                DashboardSection::Payment,
                DashboardSection::MyProgrammes,
            ],
            UserStatus::WithoutRole => throw new LogicException('Dashboard is shown only to a user with a role'),
        };
    }

    public function showDetailsChangeable(Response $response, User $user): Response
    {
        return $this->view->render(
            $response,
            'participant/changeDetails.twig',
            $this->getTemplateData($this->participantRepository->getParticipantFromUser($user)),
        );
    }

    public function showDetailsChangeableAfterLock(Response $response, User $user): Response
    {
        $participant = $this->participantRepository->getParticipantFromUser($user);
        $ca = $user->event->eventType->getContentArbiterForRole($participant->getRoleOrFail());

        return $this->view->render(
            $response,
            'participant/changeDetailsAfterLock.twig',
            [
                'user' => $user,
                'person' => $participant,
                'ca' => $ca,
            ],
        );
    }

    public function changeDetailsAfterLock(Request $request, Response $response, User $user): Response
    {
        $participant = $this->participantRepository->getParticipantFromUser($user);
        $ca = $user->event->eventType->getContentArbiterForRole($participant->getRoleOrFail());
        $editableItems = $ca->getEditableAfterLockItems();

        /** @var array<string, string|null> $parsed */
        $parsed = $request->getParsedBody();
        $this->participantService->updateEditableAfterLockFields($participant, $parsed, $editableItems);
        $this->flashNotices($this->participantFileService->handleUploadedFiles($participant, $request, $editableItems));

        $editedSlugs = array_map(fn (ContentArbiterItem $item) => $item->slug, $editableItems);
        $this->logger->info('Changed details after lock for participant', [
            'participantId' => $participant->id,
            'userId' => $user->id,
            'fields' => $editedSlugs,
        ]);

        $this->flashMessages->success('flash.success.detailsSaved');

        return $this->redirect($request, $response, 'landing');
    }

    public function changeDetails(Request $request, Response $response, User $user): Response
    {
        $participant = $this->participantRepository->getParticipantFromUser($user);

        /** @var array<string, string|null> $parsed */
        $parsed = $request->getParsedBody();
        $ca = $user->event->eventType->getContentArbiterForRole($participant->getRoleOrFail());
        $this->participantService->addParamsIntoParticipant($participant, $parsed, $ca->getParticipantEditableItems());
        $this->flashNotices($this->participantFileService->handleUploadedFiles(
            $participant,
            $request,
            $ca->getParticipantEditableItems(),
        ));

        $this->participantRepository->persist($participant);
        $this->flashMessages->success('flash.success.detailsSaved');

        return $this->redirect($request, $response, 'landing');
    }

    public function showCloseRegistration(Request $request, Response $response, User $user): Response
    {
        $participant = $this->participantRepository->getParticipantFromUser($user);

        $closeResult = $this->participantService->isCloseRegistrationValid($participant);
        $this->flashRegistrationCloseResult($closeResult);

        if ($closeResult->isValid) {
            return $this->view->render(
                $response,
                'participant/closeRegistration.twig',
                ['dataProtectionUrl' => $user->event->dataProtectionUrl],
            );
        }

        return $this->redirect($request, $response, 'dashboard');
    }

    public function closeRegistration(Request $request, Response $response, User $user): Response
    {
        $participant = $this->participantRepository->getParticipantFromUser($user);
        $closeResult = $this->participantService->closeRegistration($participant);

        if ($closeResult->isValid) {
            $this->flashMessages->success('flash.success.locked');
            $this->logger->info('Locked registration for IST', [
                'participantId' => $participant->id,
                'userId' => $user->id,
            ]);

            return $this->redirect($request, $response, 'dashboard', queryParams: ['celebrate' => '1']);
        }

        $this->flashRegistrationCloseResult($closeResult);

        return $this->redirect($request, $response, 'dashboard');
    }

    public function downloadReceipt(Request $request, Response $response, User $user): Response
    {
        $participant = $this->participantRepository->getParticipantFromUser($user);

        if ($user->event->eventType->showReceiptToParticipant($participant) === false) {
            $this->flashMessages->error('flash.error.receiptNotAllowed');
            $this->sentryCollector->collect(new Exception('Receipt not allowed'));

            return $this->redirect($request, $response, 'dashboard');
        }

        $stream = fopen('php://temp', 'rb+');
        if ($stream === false) {
            $this->flashMessages->error('flash.error.cannotAccessTemp');
            $this->sentryCollector->collect(new Exception('Cannot access temp file'));

            return $this->redirect($request, $response, 'dashboard');
        }

        fwrite($stream, $this->pdfGenerator->generatePdfReceipt(
            $participant,
            $user->event->eventType->getReceiptTemplateName($participant),
        ));
        rewind($stream);

        return $response->withHeader('Content-Type', 'application/pdf')->withBody(new Stream($stream));
    }

    public function showTransferTicket(
        Request $request,
        Response $response,
        User $user,
        string $csrfName,
        string $csrfValue,
    ): Response {
        $from = $this->participantRepository->getParticipantFromUser($user);
        $tieCodeRaw = $request->getQueryParams()['tieCode'] ?? null;
        $tieCode = is_string($tieCodeRaw) ? $tieCodeRaw : null;

        $to = null;
        $transferPossible = false;
        if ($tieCode !== null && $tieCode !== '') {
            $to = $this->participantRepository->findOneByTieCodeAndEvent($tieCode, $user->event);
            if ($this->isTransferToSelf($from, $to)) {
                $this->flashMessages->warning('flash.warning.cannotTransferToYourself');
                $to = null;
                $tieCode = null;
            } elseif ($to === null) {
                $this->flashMessages->warning('flash.warning.transferRecipientNotFound');
            } else {
                $check = $this->paymentTransferService->checkPaymentTransfer($from, $to);
                $this->flashCheckResult($check);
                $transferPossible = $check->isAllowed();
            }
        }

        return $this->view->render($response, 'participant/transferTicket.twig', [
            'from' => $from,
            'to' => $to,
            'tieCode' => $tieCode,
            'transferPossible' => $transferPossible,
            'csrfName' => $csrfName,
            'csrfValue' => $csrfValue,
        ]);
    }

    public function transferTicket(Request $request, Response $response, User $user): Response
    {
        $from = $this->participantRepository->getParticipantFromUser($user);
        $tieCode = $this->getParameterFromBody($request, 'tieCode');

        if ($tieCode === '') {
            $this->flashMessages->error('flash.error.transferFailed');

            return $this->redirect($request, $response, 'showTransferTicket');
        }

        $to = $this->participantRepository->findOneByTieCodeAndEvent($tieCode, $user->event);

        if ($this->isTransferToSelf($from, $to)) {
            $this->flashMessages->warning('flash.warning.cannotTransferToYourself');

            return $this->redirect($request, $response, 'showTransferTicket');
        }

        if ($to === null) {
            $this->flashMessages->error('flash.error.transferFailed');

            return $this->redirect($request, $response, 'showTransferTicket', queryParams: ['tieCode' => $tieCode]);
        }

        try {
            $this->paymentTransferService->transferPayment($from, $to);
        } catch (RuntimeException $e) {
            $this->flashMessages->error('flash.error.transferFailed');
            $this->sentryCollector->collect($e);

            return $this->redirect($request, $response, 'showTransferTicket', queryParams: ['tieCode' => $tieCode]);
        }

        $this->flashMessages->success('flash.success.ticketTransferred');

        return $this->redirect($request, $response, 'dashboard');
    }

    private function isTransferToSelf(Participant $from, ?Participant $to): bool
    {
        return $to !== null && $from->id === $to->id;
    }

    public function downloadFile(Request $request, Response $response, string $filename): Response
    {
        if (preg_match('/^[a-f0-9]{32}$/', $filename) !== 1) {
            // prevent possible access to filesystem with filtering the characters
            return $response->withStatus(400);
        }

        $file = $this->fileHandler->getFile($filename);

        /** @var Participant $participant */
        $participant = $request->getAttribute('participant');
        $originalFilename = $participant->getOriginalFilenameForStoredFile($filename) ?? $filename;
        $safeFilename = str_replace(["\r", "\n", '"', '\\'], '', $originalFilename);

        return $this->withUntrustedFileSecurityHeaders($response)
            ->withHeader('Content-Type', $file->mimeContentType)
            ->withHeader('Content-Disposition', 'inline; filename="' . $safeFilename . '"')
            ->withBody($file->stream);
    }

    /**
     * @return array<
     *     string,
     *     User|Participant|AbstractContentArbiter|bool
     *     |PatrolParticipant[]|TroopParticipant[]|TechnicalTeamParticipant[]
     *     |ProgrammeEnrolment[]|Programme[]
     * >
     */
    private function getTemplateData(Participant $participant): array
    {
        $user = $participant->getUserButNotNull();
        $participants = [];
        if ($participant instanceof PatrolLeader) {
            $participants = $this->patrolParticipantRepository->findAllPatrolParticipantsForPatrolLeader($participant);
        } elseif ($participant instanceof TroopLeader) {
            $participants = $this->troopParticipantRepository->findAllTroopParticipantsForTroopLeader($participant);
        } elseif ($participant instanceof TechnicalTeamLeader) {
            $participants = $this->technicalTeamParticipantRepository->findAllForTechnicalTeamLeader($participant);
        }

        $ca = $user->event->eventType->getContentArbiterForRole($participant->getRoleOrFail());

        return [
            'user' => $user,
            'person' => $participant,
            'participants' => $participants,
            'ca' => $ca,
            'detailsEditableAfterLock' => $this->isDetailsEditableAfterLock($participant, $ca),
            'ownerTicketTransferAllowed' => $participant->canTransferOwnerTicket(),
            'enrolledProgrammes' => $this->programmeEnrolmentService->getDashboardEnrolments($participant),
            'autoenrolledProgrammes' => $this->programmeEnrolmentService
                ->getDashboardAutoenrolledProgrammes($participant),
            'programmeSelfEnrolmentOpen' => $this->programmeEnrolmentService->isSelfEnrolmentOpenFor($participant),
        ];
    }

    /**
     * @return array<int, list<ParticipantDeal>>
     */
    private function getMemberDeals(Participant $leader, string $apiBaseUrl): array
    {
        if ($leader instanceof TechnicalTeamLeader) {
            $members = $this->technicalTeamParticipantRepository->findAllForTechnicalTeamLeader($leader);
            $getDeals = fn (Participant $member): array => $this->dealService->getOfferedDeals($member, $apiBaseUrl);
        } elseif ($leader instanceof TroopLeader) {
            $members = $this->troopParticipantRepository->findAllTroopParticipantsForTroopLeader($leader);
            $getDeals = $this->dealService->getOfferedDealMarks(...);
        } else {
            return [];
        }

        return array_combine(
            array_map(static fn (Participant $member): int => $member->id, $members),
            array_map($getDeals, $members),
        );
    }

    private function isDetailsEditableAfterLock(Participant $participant, AbstractContentArbiter $ca): bool
    {
        return array_filter(
            $ca->getEditableAfterLockItems(),
            fn (ContentArbiterItem $item): bool => $item->appliesToAge($participant->getAgeAtStartOfEvent()),
        ) !== [];
    }
}
