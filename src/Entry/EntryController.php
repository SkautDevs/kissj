<?php

declare(strict_types=1);

namespace kissj\Entry;

use kissj\AbstractController;
use kissj\ApiClient\AcceptsApiClients;
use kissj\ApiClient\ApiClientRepository;
use kissj\ApiClient\ApiClientType;
use kissj\Application\DateTimeUtils;
use kissj\Authorization\AllowContingentAdmins;
use kissj\Authorization\AllowIstAdmin;
use kissj\Entry\DTO\EntryAlteredParticipantDTO;
use kissj\Entry\DTO\EntryAlteredParticipantsDTO;
use kissj\Entry\DTO\EntryDateTimeDTO;
use kissj\Entry\DTO\EntryErrorDTO;
use kissj\Entry\DTO\EntryListDTO;
use kissj\Entry\DTO\EntryTicketDTO;
use kissj\Event\Event;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantService;
use kissj\Participant\Patrol\PatrolLeader;
use kissj\Participant\TechnicalTeam\TechnicalTeamLeader;
use kissj\Participant\Troop\TroopLeader;
use kissj\Participant\TshirtService;
use kissj\User\UserStatus;
use LogicException;
use OpenApi\Spec as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

class EntryController extends AbstractController
{
    public function __construct(
        private readonly ParticipantRepository $participantRepository,
        private readonly ParticipantService $participantService,
        private readonly TshirtService $tshirtService,
        private readonly ApiClientRepository $apiClientRepository,
    ) {
    }

    #[OA\Operation\Get(
        path: '/v3/entry/list',
        operationId: 'entry-list',
        summary: 'Lists the participants for the entry app, grouped by role.',
        tags: ['entry'],
        parameters: [
            new OA\Parameter\Query(
                name: 'paidOnly',
                description: '1 or a missing parameter lists only paid participants, 0 lists all; send 0 or 1.',
                schema: new OA\Schema(type: 'string', enum: ['0', '1']),
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Participants of the event, group leaders carry their group members.',
                content: new OA\Schema(ref: EntryListDTO::class),
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
        ],
        security: [new OA\Security\Requirement('entryKey')],
    )]
    #[AcceptsApiClients(ApiClientType::Entry)]
    public function list(
        Request $request,
        Response $response,
        Event $authorizedEvent,
    ): Response {
        $queryParams = $request->getQueryParams();
        $filterPaidOnly = true;
        if (array_key_exists('paidOnly', $queryParams)) {
            $filterPaidOnly = (bool)$queryParams['paidOnly'];
        } else {
            $this->logger->warning(
                'Missing data about status filtering of entry app participant list, using default "Paid only"',
            );
        }
        $participants = $this->participantRepository->getParticipantsForEntry($authorizedEvent, $filterPaidOnly);
        foreach ($participants as $role => $roleParticipants) {
            foreach ($roleParticipants as $id => $entryParticipant) {
                $participants[$role][$id] = $this->tshirtService->translateEntryParticipantTree($entryParticipant);
            }
        }

        return $this->getResponseWithJson(
            $response,
            new EntryListDTO($authorizedEvent->readableName, $authorizedEvent->slug, $participants),
        );
    }

    #[OA\Operation\Post(
        path: '/v3/entry/code/{entryCode}',
        operationId: 'entry',
        summary: 'Marks the participant with the ticket code as entered, or reports the earlier entry.',
        tags: ['entry'],
        parameters: [
            new OA\Parameter\Path(
                name: 'entryCode',
                description: 'Entry code of the participant, printed on the ticket.',
                schema: new OA\Schema(type: 'string'),
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\Schema(
                properties: [
                    new OA\Property(property: 'eventSecret', schema: new OA\Schema(
                        description: 'Entry API key of the event of the participant.',
                        type: 'string',
                    )),
                ],
                required: ['eventSecret'],
            ),
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'The participant ticket with the entry status and the time of the entry.',
                content: new OA\Schema(ref: EntryTicketDTO::class),
            ),
            new OA\Response(
                response: 403,
                description: 'The participant is unknown, has not paid, or the body lacks a valid eventSecret.',
                content: new OA\Schema(ref: EntryErrorDTO::class),
            ),
        ],
        security: [],
    )]
    public function entry(
        Request $request,
        Response $response,
        string $entryCode,
    ): Response {
        $participant = $this->participantRepository->findOneByEntryCode($entryCode);
        if ($participant === null) {
            return $this->createErrorEntryResponse($response, 'participant not found');
        }

        $bodyJson = $this->getParsedJsonFromBody($request);
        if (!array_key_exists('eventSecret', $bodyJson)) {
            return $this->createErrorEntryResponse($response, 'in JSON request key eventSecret is missing');
        }
        $eventSecret = $bodyJson['eventSecret'];
        $event = $participant->getUserButNotNull()->event;
        $entryClient = $this->apiClientRepository->findCurrentClient(
            $event,
            ApiClientType::Entry,
            DateTimeUtils::getDateTime(),
        );

        if (
            is_string($eventSecret) === false
            || $entryClient === null
            || hash_equals($entryClient->key, $eventSecret) === false
        ) {
            return $this->createErrorEntryResponse($response, 'invalid event secret');
        }

        if ($participant->getUserButNotNull()->status !== UserStatus::Paid) {
            return $this->createErrorEntryResponse($response, 'participant not paid');
        }

        $isFirstEntry = $participant->entryDate === null;
        if ($isFirstEntry) {
            $this->participantService->setAsEntered($participant);
        }
        $entryDate = $participant->entryDate ?? throw new LogicException('entry date missing after entry');

        return $this->getResponseWithJson($response, new EntryTicketDTO(
            $event->readableName,
            $participant->getFullName(),
            $participant->email,
            $participant->getAgeAtStartOfEvent(),
            $this->tshirtService->displayShape($participant->getTshirtShape()),
            $this->tshirtService->displaySize($participant->getTshirtSize()),
            $isFirstEntry ? EntryStatus::ENTRY_STATUS_VALID : EntryStatus::ENTRY_STATUS_USED,
            DateTimeUtils::formatAtom($entryDate),
        ));
    }

    #[OA\Operation\Post(
        path: '/v3/entry/participant/{participantId}',
        operationId: 'entry-participant-from-web-app',
        summary: 'Marks one participant as entered.',
        tags: ['entry'],
        parameters: [
            new OA\Parameter\Path(
                name: 'participantId',
                description: 'Identifier of a participant of the event.',
                schema: new OA\Schema(type: 'integer'),
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The participant was marked as entered, or had already entered earlier.',
                content: new OA\Schema(type: 'object', oneOf: [
                    new OA\Schema(ref: EntryAlteredParticipantDTO::class),
                    new OA\Schema(ref: EntryDateTimeDTO::class),
                ]),
            ),
            new OA\Response(
                response: 403,
                description: 'The participant does not exist in the event.',
                content: new OA\Schema(ref: EntryErrorDTO::class),
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
        ],
        security: [new OA\Security\Requirement('entryKey')],
    )]
    #[AcceptsApiClients(ApiClientType::Entry)]
    public function entryParticipantFromWebApp(
        Response $response,
        Event $authorizedEvent,
        int $participantId,
    ): Response {
        $participant = $this->participantRepository->findParticipantById($participantId, $authorizedEvent);
        if ($participant === null) {
            return $this->createErrorEntryResponse($response, 'participant not found');
        }

        if ($participant->entryDate !== null) {
            return $this->getResponseWithJson(
                $response,
                new EntryDateTimeDTO(
                    EntryStatus::ENTRY_STATUS_USED,
                    DateTimeUtils::formatAtom($participant->entryDate),
                ),
            );
        }

        $this->participantService->setAsEntered($participant);

        return $this->getResponseWithJson(
            $response,
            new EntryAlteredParticipantDTO(EntryStatus::ENTRY_STATUS_VALID, $participant->id),
        );
    }

    #[OA\Operation\Post(
        path: '/v3/leave/participant/{participantId}',
        operationId: 'leave-participant-from-web-app',
        summary: 'Marks one entered participant as left.',
        tags: ['entry'],
        parameters: [
            new OA\Parameter\Path(
                name: 'participantId',
                description: 'Identifier of a participant of the event.',
                schema: new OA\Schema(type: 'integer'),
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The participant was marked as left, or had already left earlier.',
                content: new OA\Schema(type: 'object', oneOf: [
                    new OA\Schema(ref: EntryAlteredParticipantDTO::class),
                    new OA\Schema(ref: EntryDateTimeDTO::class),
                ]),
            ),
            new OA\Response(
                response: 403,
                description: 'The participant does not exist in the event or has not entered yet.',
                content: new OA\Schema(ref: EntryErrorDTO::class),
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
        ],
        security: [new OA\Security\Requirement('entryKey')],
    )]
    #[AcceptsApiClients(ApiClientType::Entry)]
    public function leaveParticipantFromWebApp(
        Response $response,
        Event $authorizedEvent,
        int $participantId,
    ): Response {
        $participant = $this->participantRepository->findParticipantById($participantId, $authorizedEvent);
        if ($participant === null) {
            return $this->createErrorEntryResponse($response, 'participant not found');
        }

        if ($participant->leaveDate !== null) {
            return $this->getResponseWithJson(
                $response,
                new EntryDateTimeDTO(EntryStatus::ENTRY_STATUS_VALID, null),
            );
        }

        if ($participant->entryDate === null) {
            return $this->createErrorEntryResponse($response, 'participant not entered');
        }

        $this->participantService->setAsLeaved($participant);

        return $this->getResponseWithJson(
            $response,
            new EntryAlteredParticipantDTO(EntryStatus::ENTRY_STATUS_LEAVED, $participant->id),
        );
    }

    #[AllowIstAdmin]
    #[AllowContingentAdmins]
    public function entryFromAdmin(Request $request, Response $response, Event $event, int $participantId): Response
    {
        $participant = $this->participantRepository->getParticipantById($participantId, $event);
        $this->participantService->setAsEntered($participant);
        $this->logger->info('Participant set as entered from admin', ['participantId' => $participantId]);

        return $this->redirect(
            $request,
            $response,
            'admin-mend-participant',
            [
                'participantId' => (string) $participantId,
            ],
        );
    }

    #[AllowIstAdmin]
    #[AllowContingentAdmins]
    public function unentryFromAdmin(Request $request, Response $response, Event $event, int $participantId): Response
    {
        $participant = $this->participantRepository->getParticipantById($participantId, $event);
        $this->participantService->setAsUnentered($participant);
        $this->logger->info('Participant set as NOT entered from admin', ['participantId' => $participantId]);

        return $this->redirect(
            $request,
            $response,
            'admin-mend-participant',
            [
                'participantId' => (string) $participantId,
            ],
        );
    }

    #[AllowIstAdmin]
    #[AllowContingentAdmins]
    public function unleaveFromAdmin(Request $request, Response $response, Event $event, int $participantId): Response
    {
        $participant = $this->participantRepository->getParticipantById($participantId, $event);
        $this->participantService->setAsUnleaved($participant);
        $this->logger->info('Participant set as NOT leaved from admin', ['participantId' => $participantId]);

        return $this->redirect(
            $request,
            $response,
            'admin-mend-participant',
            [
                'participantId' => (string) $participantId,
            ],
        );
    }

    /**
     * @return Participant[]|null
     */
    private function getGroupParticipantsIncludingLeader(?Participant $leader): ?array
    {
        if ($leader instanceof TroopLeader) {
            $groupParticipants = $leader->troopParticipants;
        } elseif ($leader instanceof PatrolLeader) {
            $groupParticipants = $leader->patrolParticipants;
        } elseif ($leader instanceof TechnicalTeamLeader) {
            $groupParticipants = $leader->technicalTeamParticipants;
        } else {
            return null;
        }

        return array_merge([$leader], $groupParticipants);
    }
    #[OA\Operation\Post(
        path: '/v3/entry/group/{participantId}',
        operationId: 'entry-group-from-web-app',
        summary: 'Marks the leader and the members of the group as entered.',
        tags: ['entry'],
        parameters: [
            new OA\Parameter\Path(
                name: 'participantId',
                description: 'Identifier of a group leader of the event.',
                schema: new OA\Schema(type: 'integer'),
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The group members that were not entered yet are marked as entered.',
                content: new OA\Schema(ref: EntryAlteredParticipantsDTO::class),
            ),
            new OA\Response(
                response: 403,
                description: 'The participant does not exist in the event or does not lead a group.',
                content: new OA\Schema(ref: EntryErrorDTO::class),
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
        ],
        security: [new OA\Security\Requirement('entryKey')],
    )]
    #[AcceptsApiClients(ApiClientType::Entry)]
    public function entryGroupFromWebApp(
        Response $response,
        Event $authorizedEvent,
        int $participantId,
    ): Response {
        $groupParticipants = $this->getGroupParticipantsIncludingLeader(
            $this->participantRepository->findParticipantById($participantId, $authorizedEvent),
        );

        if ($groupParticipants === null) {
            return $this->createErrorEntryResponse($response, 'one or more participants not found');
        }

        $alteredParticipantIds = [];
        foreach ($groupParticipants as $groupParticipant) {
            if ($groupParticipant->entryDate === null) {
                $alteredParticipantIds[] = $groupParticipant->id;
                $this->participantService->setAsEntered($groupParticipant);
            }
        }

        return $this->getResponseWithJson(
            $response,
            new EntryAlteredParticipantsDTO(EntryStatus::ENTRY_STATUS_VALID, $alteredParticipantIds),
        );
    }

    #[OA\Operation\Post(
        path: '/v3/leave/group/{participantId}',
        operationId: 'leave-group-from-web-app',
        summary: 'Marks the entered leader and members of the group as left.',
        tags: ['entry'],
        parameters: [
            new OA\Parameter\Path(
                name: 'participantId',
                description: 'Identifier of a group leader of the event.',
                schema: new OA\Schema(type: 'integer'),
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The entered group members that had not left yet are marked as left.',
                content: new OA\Schema(ref: EntryAlteredParticipantsDTO::class),
            ),
            new OA\Response(
                response: 403,
                description: 'The participant does not exist in the event or does not lead a group.',
                content: new OA\Schema(ref: EntryErrorDTO::class),
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
        ],
        security: [new OA\Security\Requirement('entryKey')],
    )]
    #[AcceptsApiClients(ApiClientType::Entry)]
    public function leaveGroupFromWebApp(
        Response $response,
        Event $authorizedEvent,
        int $participantId,
    ): Response {
        $groupParticipants = $this->getGroupParticipantsIncludingLeader(
            $this->participantRepository->findParticipantById($participantId, $authorizedEvent),
        );

        if ($groupParticipants === null) {
            return $this->createErrorEntryResponse($response, 'one or more participants not found');
        }

        $alteredParticipantIds = [];

        foreach ($groupParticipants as $groupParticipant) {
            if ($groupParticipant->entryDate !== null && $groupParticipant->leaveDate === null) {
                $alteredParticipantIds[] = $groupParticipant->id;
                $this->participantService->setAsLeaved($groupParticipant);
            }
        }

        return $this->getResponseWithJson(
            $response,
            new EntryAlteredParticipantsDTO(EntryStatus::ENTRY_STATUS_LEAVED, $alteredParticipantIds),
        );
    }

    private function createErrorEntryResponse(
        Response $response,
        string $reason,
    ): Response {
        return $this->getResponseWithJson(
            $response,
            new EntryErrorDTO(EntryStatus::ENTRY_STATUS_INVALID, $reason),
            403,
        );
    }
}
