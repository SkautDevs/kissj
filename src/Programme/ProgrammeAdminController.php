<?php

declare(strict_types=1);

namespace kissj\Programme;

use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use kissj\AbstractController;
use kissj\Application\DateTimeUtils;
use kissj\Authorization\Refusal;
use kissj\Device\DevicePairingRepository;
use kissj\Device\DevicePairingService;
use kissj\Event\Event;
use kissj\FileHandler\UploadFileHandler;
use kissj\Order\OrderStatus;
use kissj\Order\ParticipantOrder;
use kissj\Order\ParticipantOrderRepository;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantRole;
use kissj\Programme\Image\ProgrammeImageRepository;
use kissj\Programme\Image\ProgrammeImageService;
use kissj\Programme\Import\ProgrammeImportPreview;
use kissj\Programme\Import\ProgrammeImportService;
use kissj\Programme\Import\ProgrammeListRow;
use kissj\Programme\Place\ProgrammePlace;
use kissj\Programme\Place\ProgrammePlaceRepository;
use kissj\Programme\Place\ProgrammePlaceService;
use kissj\User\User;
use kissj\User\UserStatus;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;

class ProgrammeAdminController extends AbstractController
{
    public function __construct(
        private readonly ProgrammeService $programmeService,
        private readonly ProgrammeEnrolmentService $programmeEnrolmentService,
        private readonly ProgrammeRepository $programmeRepository,
        private readonly ProgrammeSectionRepository $programmeSectionRepository,
        private readonly UploadFileHandler $uploadFileHandler,
        private readonly ProgrammeEnrolmentRepository $programmeEnrolmentRepository,
        private readonly ParticipantRepository $participantRepository,
        private readonly DevicePairingRepository $devicePairingRepository,
        private readonly DevicePairingService $devicePairingService,
        private readonly ProgrammePlaceRepository $programmePlaceRepository,
        private readonly ProgrammePlaceService $programmePlaceService,
        private readonly ProgrammeImageRepository $programmeImageRepository,
        private readonly ProgrammeImageService $programmeImageService,
        private readonly ProgrammeImportService $programmeImportService,
        private readonly ParticipantOrderRepository $participantOrderRepository,
    ) {
    }

    public function overview(Response $response, Event $event): Response
    {
        $programmes = $this->programmeRepository->findActiveForEvent($event);

        return $this->view->render($response, 'admin/programmes-admin.twig', [
            'programmes' => $programmes,
            'imagesByProgramme' => $this->programmeImageRepository->findForProgrammes($programmes),
            'occupancy' => $this->programmeEnrolmentRepository->countActiveByProgramme($event),
            'paidOrderCounts' => $this->countPaidOrders($event),
            'event' => $event,
            'pendingPairingCount' => $this->devicePairingService->hasEventApp($event)
                ? $this->devicePairingRepository->countPendingUnexpired($event, DateTimeUtils::getDateTime())
                : null,
            'maxPendingPairings' => DevicePairingService::MAX_PENDING_PER_EVENT,
        ]);
    }

    public function purgePendingPairings(Request $request, Response $response, Event $event): Response
    {
        if ($this->devicePairingService->hasEventApp($event) === false) {
            throw new HttpNotFoundException($request);
        }

        $count = $this->devicePairingService->purgePending($event);
        $this->flashMessages->success('flash.success.devicePairingsPurged', ['%count%' => (string)$count]);

        return $this->redirect($request, $response, 'admin-programmes');
    }

    public function saveWindow(Request $request, Response $response, Event $event): Response
    {
        $start = $this->getParameterFromBody($request, 'programmeEnrolmentStart');
        $end = $this->getParameterFromBody($request, 'programmeEnrolmentEnd');

        $startDate = $start === '' ? null : $this->parseDatetime($start);
        $endDate = $end === '' ? null : $this->parseDatetime($end);
        $isInvalid = ($start !== '' && $startDate === null)
            || ($end !== '' && $endDate === null)
            || ($startDate !== null && $endDate !== null && $endDate <= $startDate);
        if ($isInvalid) {
            $this->flashMessages->error('flash.error.programmeInvalidTime');

            return $this->redirect($request, $response, 'admin-programmes');
        }

        $this->programmeService->saveEnrolmentWindow($event, $startDate, $endDate);
        $this->flashMessages->success('flash.success.programmeWindowSaved');

        return $this->redirect($request, $response, 'admin-programmes');
    }

    public function showCreate(Response $response, Event $event): Response
    {
        return $this->renderForm($response, $event, null);
    }

    public function create(Request $request, Response $response, Event $event): Response
    {
        $start = $this->parseDatetime($this->getParameterFromBody($request, 'start'));
        $end = $this->parseDatetime($this->getParameterFromBody($request, 'end'));
        if ($start === null || $end === null || $end <= $start) {
            $this->flashMessages->error('flash.error.programmeInvalidTime');

            return $this->redirect($request, $response, 'admin-programme-new');
        }

        $programme = $this->programmeService->createProgramme(
            $event,
            $this->programmeDataFromRequest($request, $event, $start, $end),
        );
        $this->addUploadedImages($programme, $request);
        $this->flashMessages->success('flash.success.programmeSaved');

        return $this->redirect($request, $response, 'admin-programmes');
    }

    public function showImport(Response $response, Event $event): Response
    {
        return $this->renderImport($response, $event, null, '', false);
    }

    public function import(Request $request, Response $response, Event $event, User $user): Response
    {
        $csv = $this->getParameterFromBody($request, 'csv');
        $preview = $this->programmeImportService->preview($event, $csv);
        if ($this->getParameterFromBody($request, 'action') !== 'apply') {
            return $this->renderImport($response, $event, $preview, $csv, false);
        }

        if ($preview->fingerprint !== $this->getParameterFromBody($request, 'fingerprint')) {
            return $this->renderImport($response, $event, $preview, $csv, true);
        }

        $result = $this->programmeImportService->apply($event, $csv, $user);
        if ($result->canApply() === false) {
            return $this->renderImport($response, $event, $result, $csv, false);
        }

        $this->flashMessages->success('flash.success.programmeImportApplied', [
            '%created%' => (string)count($result->creates),
            '%updated%' => (string)count($result->updates),
        ]);
        $droppingCount = count($result->getUpdatesDroppingPrices());
        if ($droppingCount > 0) {
            $this->flashMessages->warning(
                'flash.warning.programmeImportPricesDropped',
                ['%count%' => (string)$droppingCount],
            );
        }

        return $this->redirect($request, $response, 'admin-programme-import');
    }

    public function showEdit(Response $response, Event $event, int $programmeId): Response
    {
        return $this->renderForm($response, $event, $this->programmeRepository->getActiveById($programmeId, $event));
    }

    public function update(Request $request, Response $response, Event $event, int $programmeId): Response
    {
        $programme = $this->programmeRepository->getActiveById($programmeId, $event);
        $start = $this->parseDatetime($this->getParameterFromBody($request, 'start'));
        $end = $this->parseDatetime($this->getParameterFromBody($request, 'end'));
        if ($start === null || $end === null || $end <= $start) {
            $this->flashMessages->error('flash.error.programmeInvalidTime');

            return $this->redirect(
                $request,
                $response,
                'admin-programme-edit',
                ['programmeId' => (string)$programmeId],
            );
        }

        $tookEnrolment = $programme->takesEnrolment();
        $this->programmeService->updateProgramme(
            $programme,
            $this->programmeDataFromRequest($request, $event, $start, $end),
        );
        $this->addUploadedImages($programme, $request);
        $this->warnAboutConflicts($programme);
        if ($tookEnrolment && $programme->isOpen()) {
            $this->warnAboutKeptEnrolments($programme);
        }
        $this->flashMessages->success('flash.success.programmeSaved');

        return $this->redirect($request, $response, 'admin-programmes');
    }

    private function warnAboutConflicts(Programme $programme): void
    {
        if ($programme->takesEnrolment() === false) {
            return;
        }

        $conflictCount = $this->programmeEnrolmentRepository->countParticipantsWithConflictsOf($programme);
        if ($conflictCount > 0) {
            $this->flashMessages->warning(
                'flash.warning.programmeConflicts',
                ['%count%' => (string)$conflictCount],
            );
        }
    }

    private function warnAboutKeptEnrolments(Programme $programme): void
    {
        $enrolmentCount = $this->programmeEnrolmentRepository->countActiveForProgramme($programme);
        if ($enrolmentCount > 0) {
            $this->flashMessages->warning(
                'flash.warning.programmeOpenedWithEnrolments',
                ['%count%' => (string)$enrolmentCount],
            );
        }
    }

    public function delete(Request $request, Response $response, Event $event, int $programmeId): Response
    {
        $programme = $this->programmeRepository->getActiveById($programmeId, $event);
        $this->programmeService->deleteProgramme($programme);
        $this->flashMessages->success('flash.success.programmeDeleted');

        return $this->redirect($request, $response, 'admin-programmes');
    }

    public function detail(Response $response, Event $event, int $programmeId): Response
    {
        $programme = $this->programmeRepository->getActiveById($programmeId, $event);
        $enrolments = $this->programmeEnrolmentRepository->findActiveForProgramme($programme);

        $irregularEnrolmentIds = [];
        foreach ($enrolments as $enrolment) {
            $enrolmentParticipant = $enrolment->participant;
            $role = $enrolmentParticipant->role;
            if (
                $role === null
                || $programme->isForRole($role) === false
                || $programme->isForSubcamp($enrolmentParticipant->getGroupSubcamp()) === false
                || $enrolmentParticipant->getUserButNotNull()->status !== UserStatus::Paid
            ) {
                $irregularEnrolmentIds[] = $enrolment->id;
            }
        }

        $liveOrders = $this->participantOrderRepository->findLiveByEnrolmentIds(
            array_map(static fn (ProgrammeEnrolment $enrolment): int => $enrolment->id, $enrolments),
        );

        return $this->view->render($response, 'admin/programmeDetail-admin.twig', [
            'programme' => $programme,
            'enrolments' => $enrolments,
            'occupancy' => $this->programmeEnrolmentRepository->countActiveByProgramme($event),
            'irregularEnrolmentIds' => $irregularEnrolmentIds,
            'paymentLabelKeys' => array_map($this->getPaymentLabelKey(...), $liveOrders),
            'paidEnrolmentIds' => array_keys(array_filter(
                $liveOrders,
                static fn (ParticipantOrder $order): bool => $order->getStatus() === OrderStatus::Paid,
            )),
            'hasImage' => $this->programmeImageRepository->findFirstForProgramme($programme) !== null,
            'event' => $event,
        ]);
    }

    public function assign(Request $request, Response $response, Event $event, int $programmeId): Response
    {
        $programme = $this->programmeRepository->getActiveById($programmeId, $event);
        $participant = $this->participantRepository->findParticipantById(
            (int)$this->getParameterFromBody($request, 'participantId'),
            $event,
        );
        if ($participant === null) {
            $this->flashMessages->warning('flash.warning.programmeParticipantNotFound');

            return $this->redirectToDetail($request, $response, $programmeId);
        }

        $this->programmeEnrolmentService->adminAssign($programme, $participant);
        $this->flashMessages->success('flash.success.programmeParticipantAssigned');

        return $this->redirectToDetail($request, $response, $programmeId);
    }

    public function remove(
        Request $request,
        Response $response,
        Event $event,
        int $programmeId,
        int $participantId,
    ): Response {
        $programme = $this->programmeRepository->getActiveById($programmeId, $event);
        $participant = $this->participantRepository->getParticipantById($participantId, $event);
        $this->programmeEnrolmentService->adminRemove($programme, $participant);
        $this->flashMessages->success('flash.success.programmeParticipantRemoved');

        return $this->redirectToDetail($request, $response, $programmeId);
    }

    /**
     * @return array<int, int> programme id => number of paid orders
     */
    private function countPaidOrders(Event $event): array
    {
        return $event->eventType->isPaidProgrammesAllowed()
            ? $this->participantOrderRepository->countPaidByProgramme($event)
            : [];
    }

    private function getPaymentLabelKey(ParticipantOrder $order): string
    {
        $status = $order->getStatus();

        return $status === OrderStatus::Paid ? 'programme.admin.paid' : 'orders-admin.status.' . $status->value;
    }

    private function renderImport(
        Response $response,
        Event $event,
        ?ProgrammeImportPreview $preview,
        string $csv,
        bool $isStale,
    ): Response {
        return $this->view->render($response, 'admin/programmeImport-admin.twig', [
            'preview' => $preview,
            'csv' => $csv,
            'isStale' => $isStale,
            'expectedHeader' => implode(',', ProgrammeListRow::HEADER),
            'columns' => ProgrammeListRow::HEADER,
            'roles' => ParticipantRole::all(),
            'subcampOptions' => $event->eventType->getSubcampOptions(),
            'event' => $event,
        ]);
    }

    private function renderForm(Response $response, Event $event, ?Programme $programme): Response
    {
        return $this->view->render($response, 'admin/programmeEdit-admin.twig', [
            'programme' => $programme,
            'sections' => $this->programmeSectionRepository->findForEvent($event),
            'places' => $this->programmePlaceRepository->findForEvent($event),
            'selectedPlaceId' => $programme?->programmePlace?->id,
            'images' => $programme === null ? [] : $this->programmeImageRepository->findForProgramme($programme),
            'allRoles' => ParticipantRole::all(),
            'subcampOptions' => $event->eventType->getSubcampOptions(),
            'maxPrice' => Programme::MAX_PRICE,
            'paidOrderCount' => $programme === null ? 0 : $this->countPaidOrders($event)[$programme->id] ?? 0,
            'event' => $event,
        ]);
    }

    private function programmeDataFromRequest(
        Request $request,
        Event $event,
        DateTimeImmutable $start,
        DateTimeImmutable $end,
    ): ProgrammeData {
        $prices = $this->pricesFromRequest($request);

        return new ProgrammeData(
            $this->getParameterFromBody($request, 'name'),
            $this->getParameterFromBody($request, 'description'),
            $start,
            $end,
            $this->capacityFromRequest($request),
            $this->isCheckboxCheckedInBody($request, 'isAutoenrolled'),
            $this->rolesFromRequest($request),
            $this->subcampsFromRequest($request, $event),
            $this->getSectionFromRequest($request, $event),
            // last, so that a refused form does not leave a newly created place behind
            $this->placeFromRequest($request, $event),
            $prices,
        );
    }

    private function capacityFromRequest(Request $request): ?int
    {
        $capacity = $this->getParameterFromBody($request, 'capacity');
        if ($capacity === '') {
            return null;
        }

        return max(1, (int)$capacity);
    }

    private function placeFromRequest(Request $request, Event $event): ?ProgrammePlace
    {
        $newPlaceName = trim($this->getOptionalParameterFromBody($request, 'newPlaceName'));
        if ($newPlaceName !== '') {
            return $this->programmePlaceService->findOrCreateByName($event, $newPlaceName);
        }

        $placeId = $this->getOptionalParameterFromBody($request, 'placeId');
        if ($placeId === '') {
            return null;
        }

        return $this->programmePlaceRepository->getForEventById((int)$placeId, $event);
    }

    private function getSectionFromRequest(Request $request, Event $event): ProgrammeSection
    {
        return $this->programmeSectionRepository->getForEventById(
            (int)$this->getParameterFromBody($request, 'sectionId'),
            $event,
        );
    }

    private function parseDatetime(string $value): ?DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, new DateTimeZone(DateTimeUtils::TIMEZONE));

        if ($parsed === false || DateTimeImmutable::getLastErrors() !== false) {
            return null;
        }

        return $parsed;
    }

    /**
     * @return list<ParticipantRole>
     */
    private function rolesFromRequest(Request $request): array
    {
        return array_map(ParticipantRole::from(...), $this->getStringListFromBody($request, 'roles'));
    }

    /**
     * @return list<string>
     */
    private function subcampsFromRequest(Request $request, Event $event): array
    {
        $posted = $this->getStringListFromBody($request, 'subcamps');
        $unknown = array_diff($posted, array_keys($event->eventType->getSubcampOptions()));
        if ($unknown !== []) {
            throw new LogicException('Unknown programme subcamp: ' . implode(', ', $unknown));
        }

        return $event->eventType->canonicalSubcamps($posted);
    }

    /**
     * @return array<string, int>
     */
    private function pricesFromRequest(Request $request): array
    {
        return array_map(
            static fn (string $price): int => ctype_digit($price) ? (int)$price : 0,
            $this->getStringMapFromBody($request, 'prices'),
        );
    }

    private function addUploadedImages(Programme $programme, Request $request): void
    {
        $resolved = $this->uploadFileHandler->resolveUploadedImages($request, 'images');
        $notices = $resolved->notices;
        foreach ($resolved->files as $uploadedImage) {
            $refusal = $this->programmeImageService->addUpload($programme, $uploadedImage);
            if ($refusal !== null) {
                $notices[] = new Refusal($refusal, ['%name%' => $uploadedImage->getClientFilename() ?? '']);
            }
        }

        $this->flashNotices($notices);
    }

    private function redirectToDetail(Request $request, Response $response, int $programmeId): Response
    {
        return $this->redirect($request, $response, 'admin-programme-detail', ['programmeId' => (string)$programmeId]);
    }
}
