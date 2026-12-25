<?php

declare(strict_types=1);

namespace kissj\Export;

use Exception;
use kissj\AbstractController;
use kissj\Application\DateTimeUtils;
use kissj\Authorization\AllowContingentAdmins;
use kissj\Event\Event;
use kissj\Participant\Admin\SubcampAssignmentService;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantRole;
use kissj\Participant\ParticipantService;
use kissj\Participant\ParticipantStatisticsService;
use kissj\PdfGenerator\PdfGenerator;
use kissj\Programme\Programme;
use kissj\Programme\ProgrammeEnrolment;
use kissj\Programme\ProgrammeEnrolmentRepository;
use kissj\Programme\ProgrammeRepository;
use kissj\User\User;
use League\Csv\Bom;
use League\Csv\EscapeFormula;
use League\Csv\Writer;
use LogicException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Stream;
use SplTempFileObject;

class ExportController extends AbstractController
{
    private const int BLANK_BADGES_MAX_COUNT = 200;

    public function __construct(
        private readonly ExportService $exportService,
        private readonly ParticipantRepository $participantRepository,
        private readonly ParticipantStatisticsService $participantStatisticsService,
        private readonly PdfGenerator $pdfGenerator,
        private readonly ParticipantService $participantService,
        private readonly ProgrammeRepository $programmeRepository,
        private readonly ProgrammeEnrolmentRepository $programmeEnrolmentRepository,
        private readonly SubcampAssignmentService $subcampAssignmentService,
    ) {
    }

    #[AllowContingentAdmins]
    public function exportHealthData(
        Response $response,
        User $user,
        Event $event,
    ): Response {
        $csvRows = $this->exportService->healthDataToCSV($event, $user);
        $this->logger->info('Exported health data about participants', ['userId' => $user->id]);

        return $this->outputCSVresponse($response, $csvRows, $event->slug . '_health');
    }

    #[AllowContingentAdmins]
    public function exportPaidData(
        Response $response,
        User $user,
        Event $event,
    ): Response {
        $csvRows = $this->exportService->paidContactDataToCSV($event, $user);
        $this->logger->info('Exported data about participants which paid', ['userId' => $user->id]);

        return $this->outputCSVresponse($response, $csvRows, $event->slug . '_paid');
    }

    #[AllowContingentAdmins]
    public function exportFullData(
        Response $response,
        User $user,
        Event $event,
    ): Response {
        $csvRows = $this->exportService->allRegistrationDataToCSV($event, $user);
        $this->logger->info('Exported FULL current data about participants', ['userId' => $user->id]);

        return $this->outputCSVresponse($response, $csvRows, $event->slug . '_full');
    }

    public function exportProgrammes(Response $response, User $user, Event $event): Response
    {
        $csvRows = $this->exportService->programmeEnrolmentsToCSV($event, $user);

        return $this->outputCSVresponse($response, $csvRows, $event->slug . '_programmes');
    }

    public function exportProgrammesList(Response $response, Event $event): Response
    {
        $csvRows = $this->exportService->programmeListToCSV($event);

        return $this->outputMultilineCSVresponse($response, $csvRows, $event->slug . '_programmes_list');
    }

    public function exportSubcampAssignment(Response $response, Event $event): Response
    {
        return $this->outputMultilineCSVresponse(
            $response,
            $this->subcampAssignmentService->getSheetRows($event),
            $event->slug . '_subcamp_assignment',
        );
    }

    #[AllowContingentAdmins]
    public function exportFoodSummary(
        Response $response,
        User $user,
        Event $event,
    ): Response {
        $csvRows = $this->participantStatisticsService
            ->createParticipantFoodPlanFromEvent($event, false)
            ->aggregatedToCSV();
        $this->logger->info('Exported participants food summary', ['userId' => $user->id]);

        return $this->outputCSVresponse($response, $csvRows, $event->slug . '_food');
    }

    #[AllowContingentAdmins]
    public function exportFoodPatrolsAndTroops(
        Response $response,
        User $user,
        Event $event,
    ): Response {
        $csvRows = $this->participantStatisticsService->createParticipantFoodPlanFromEvent(
            $event,
            true,
            [
                ParticipantRole::PatrolLeader,
                ParticipantRole::PatrolParticipant,
                ParticipantRole::TroopLeader,
                ParticipantRole::TroopParticipant,
                ParticipantRole::TechnicalTeamLeader,
                ParticipantRole::TechnicalTeamParticipant,
            ],
        )->aggregatedToCSV();
        $this->logger->info('Exported patrols and troops food summary', ['userId' => $user->id]);

        return $this->outputCSVresponse($response, $csvRows, $event->slug . '_patrol_troop_food');
    }

    /**
     * @param array<array<string>> $csvRows
     */
    private function outputCSVresponse(
        Response $response,
        array $csvRows,
        string $fileName,
    ): Response {
        $csv = $this->createCsvWriter();
        $csv->addFormatter(new CsvCellFlattener());
        $csv->addFormatter((new EscapeFormula())->escapeRecord(...));
        $csv->insertAll($csvRows);

        return $this->respondWithCsv($response, $csv, $fileName);
    }

    /**
     * @param array<array<string>> $csvRows
     */
    private function outputMultilineCSVresponse(
        Response $response,
        array $csvRows,
        string $fileName,
    ): Response {
        $csv = $this->createCsvWriter();
        $csv->setEscape('');
        $csv->addFormatter((new EscapeFormula())->escapeRecord(...));
        $csv->insertAll($csvRows);

        return $this->respondWithCsv($response, $csv, $fileName);
    }

    private function createCsvWriter(): Writer
    {
        $csv = Writer::from(new SplTempFileObject());
        $csv->setDelimiter(',');
        $csv->setOutputBOM(Bom::Utf8);

        return $csv;
    }

    private function respondWithCsv(Response $response, Writer $csv, string $fileName): Response
    {
        $fileName .= '_' . DateTimeUtils::formatAtom(DateTimeUtils::getDateTime());

        $response = $response->withAddedHeader('Content-Type', 'text/csv');
        $response = $response->withAddedHeader('Content-Disposition', 'attachment; filename="' . $fileName . '.csv";');
        $response = $response->withAddedHeader('Expires', '0');
        $response = $response->withAddedHeader('Cache-Control', 'no-cache, no-store, must-revalidate');
        $response = $response->withAddedHeader('Pragma', 'no-cache');

        $body = $response->getBody();
        $body->write($csv->toString());

        return $response->withBody($body);
    }

    #[AllowContingentAdmins]
    public function exportPatrolsRoster(
        Request $request,
        Response $response,
        Event $event,
    ): Response {
        if ($event->allowPatrols === false) {
            $this->flashMessages->error('flash.error.patrolsNotAllowed');
            $this->sentryCollector->collect(new Exception('Patrols are not allowed, but user tried to export roster'));

            return $this->redirect($request, $response, 'dashboard');
        }

        $patrolsRoster = $this->participantService->getPatrolsRoster($event);

        return $this->streamPdf(
            $response,
            $this->pdfGenerator->generatePatrolRoster(
                $event,
                $patrolsRoster,
                $event->eventType->getRosterTemplateName(),
            ),
            $event->slug . '_patrols_roster',
        );
    }

    public function showBadgesForm(Response $response, Event $event): Response
    {
        return $this->view->render($response, 'admin/badges-admin.twig', [
            'event' => $event,
            'availableRoles' => $event->getAvailableRoles(),
        ]);
    }

    public function exportBadges(Request $request, Response $response, Event $event, User $user): Response
    {
        $allowedRoles = $event->getAvailableRoles();
        $rawRoles = $request->getQueryParams()['roles'] ?? [];
        if (!is_array($rawRoles)) {
            $rawRoles = [];
        }

        $selectedRoles = [];
        foreach ($rawRoles as $rawRole) {
            if (!is_string($rawRole)) {
                continue;
            }

            $role = ParticipantRole::tryFrom($rawRole);
            if ($role instanceof ParticipantRole && in_array($role, $allowedRoles, true)) {
                $selectedRoles[] = $role;
            }
        }

        if ($selectedRoles === []) {
            $this->flashMessages->warning('flash.warning.noRolesSelected');

            return $this->redirect($request, $response, 'admin-badges-form', ['eventSlug' => $event->slug]);
        }

        $participants = $this->participantRepository->getParticipantsForBadges($event, $selectedRoles);
        $this->logger->info('Generated badges', ['eventSlug' => $event->slug, 'userId' => $user->id]);

        $roleShorthands = implode('-', array_map(
            static fn (ParticipantRole $role): string => $role->value,
            $selectedRoles,
        ));

        return $this->streamPdf(
            $response,
            $this->pdfGenerator->generateBadges($event, $participants),
            $event->slug . '_badges_' . $roleShorthands,
        );
    }

    public function exportBlankBadges(Request $request, Response $response, Event $event): Response
    {
        $rawCount = $request->getQueryParams()['count'] ?? 0;
        $count = is_numeric($rawCount) ? (int)$rawCount : 0;
        $count = max(1, min($count, self::BLANK_BADGES_MAX_COUNT));

        return $this->streamPdf(
            $response,
            $this->pdfGenerator->generateBlankBadges($event, $count),
            $event->slug . '_badges_blank',
        );
    }

    public function exportProgrammesPrint(Response $response, Event $event): Response
    {
        $sheets = $this->buildAttendanceSheets($event, null);

        return $this->streamPdf(
            $response,
            $this->pdfGenerator->generateProgrammeAttendance($event, $sheets),
            $event->slug . '_programmes',
        );
    }

    public function printProgramme(Response $response, Event $event, int $programmeId): Response
    {
        $this->programmeRepository->getActiveById($programmeId, $event);
        $sheets = $this->buildAttendanceSheets($event, $programmeId);

        return $this->streamPdf(
            $response,
            $this->pdfGenerator->generateProgrammeAttendance($event, $sheets),
            $event->slug . '_programme_' . $programmeId,
        );
    }

    /**
     * @return list<array{programme: Programme, enrolments: list<ProgrammeEnrolment>}>
     */
    private function buildAttendanceSheets(Event $event, ?int $onlyProgrammeId): array
    {
        $enrolmentsByProgramme = $this->programmeEnrolmentRepository
            ->findActiveForEventGroupedByProgramme($event);
        $sheets = [];
        foreach ($this->programmeRepository->findActiveForEvent($event) as $programme) {
            if ($programme->isAutoenrolled) {
                continue;
            }
            if ($onlyProgrammeId !== null && $programme->id !== $onlyProgrammeId) {
                continue;
            }
            $enrolments = $enrolmentsByProgramme[$programme->id] ?? [];
            if ($onlyProgrammeId === null && $programme->isOpen() && $enrolments === []) {
                continue;
            }
            $sheets[] = [
                'programme' => $programme,
                'enrolments' => $enrolments,
            ];
        }

        return $sheets;
    }

    private function streamPdf(Response $response, string $pdf, string $fileName): Response
    {
        $stream = fopen('php://temp', 'rb+');
        if ($stream === false) {
            $exception = new LogicException('Cannot access temp stream for PDF export');
            $this->sentryCollector->collect($exception);

            throw $exception;
        }

        fwrite($stream, $pdf);
        rewind($stream);

        $timestamp = DateTimeUtils::getDateTime()->format('Y-m-d_H-i-s');

        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'inline; filename="' . $fileName . '_' . $timestamp . '.pdf"')
            ->withBody(new Stream($stream));
    }
}
