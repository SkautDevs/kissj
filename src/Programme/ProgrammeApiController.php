<?php

declare(strict_types=1);

namespace kissj\Programme;

use kissj\AbstractController;
use kissj\ApiClient\AcceptsApiClients;
use kissj\ApiClient\ApiClientType;
use kissj\Application\DateTimeUtils;
use kissj\Authorization\DTO\ApiErrorDTO;
use kissj\Deal\DealService;
use kissj\Deal\ParticipantDeal;
use kissj\Event\Event;
use kissj\Order\OrderStatus;
use kissj\Participant\EntryCodeVisibility;
use kissj\Participant\Participant;
use kissj\Participant\ParticipantRepository;
use kissj\Participant\ParticipantRole;
use kissj\Participant\Patrol\PatrolLeader;
use kissj\Participant\Patrol\PatrolParticipant;
use kissj\Participant\TieCodeVisibility;
use kissj\Participant\Troop\TroopLeader;
use kissj\Participant\Troop\TroopParticipant;
use kissj\Payment\Payment;
use kissj\Programme\DTO\ProgrammeApiDealDTO;
use kissj\Programme\DTO\ProgrammeApiEnrolmentsDTO;
use kissj\Programme\DTO\ProgrammeApiEnrolmentWindowDTO;
use kissj\Programme\DTO\ProgrammeApiGroupDTO;
use kissj\Programme\DTO\ProgrammeApiImageDTO;
use kissj\Programme\DTO\ProgrammeApiListDTO;
use kissj\Programme\DTO\ProgrammeApiOccupancyDTO;
use kissj\Programme\DTO\ProgrammeApiOfferDTO;
use kissj\Programme\DTO\ProgrammeApiOkDTO;
use kissj\Programme\DTO\ProgrammeApiOrderDTO;
use kissj\Programme\DTO\ProgrammeApiParticipantDTO;
use kissj\Programme\DTO\ProgrammeApiParticipantEnrolmentsDTO;
use kissj\Programme\DTO\ProgrammeApiParticipantIdsDTO;
use kissj\Programme\DTO\ProgrammeApiParticipantProgrammesDTO;
use kissj\Programme\DTO\ProgrammeApiPaymentDTO;
use kissj\Programme\DTO\ProgrammeApiPlaceDTO;
use kissj\Programme\DTO\ProgrammeApiProgrammeDTO;
use kissj\Programme\DTO\ProgrammeApiProgrammeOccupancyDTO;
use kissj\Programme\DTO\ProgrammeApiSectionDTO;
use kissj\Programme\DTO\ProgrammeApiSubcampDTO;
use kissj\Programme\Image\ProgrammeImage;
use kissj\Programme\Image\ProgrammeImageRepository;
use kissj\Programme\Place\ProgrammePlace;
use kissj\Programme\Place\ProgrammePlaceRepository;
use kissj\User\UserStatus;
use LogicException;
use OpenApi\Spec as OA;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use stdClass;

class ProgrammeApiController extends AbstractController
{
    private const int SWAP_WITHDRAW_LIMIT = 10;
    private const string CONFIRMED_PRICE_DESCRIPTION = 'The price from the offer of the programme that the participant'
        . ' agreed to pay. Leave it out or send 0 for a programme without an offer.';

    public function __construct(
        private readonly ProgrammeSectionRepository $programmeSectionRepository,
        private readonly ProgrammeRepository $programmeRepository,
        private readonly ProgrammeEnrolmentRepository $programmeEnrolmentRepository,
        private readonly ProgrammeEnrolmentService $programmeEnrolmentService,
        private readonly ProgrammeOrderService $programmeOrderService,
        private readonly ProgrammePricing $programmePricing,
        private readonly ProgrammePlaceRepository $programmePlaceRepository,
        private readonly ProgrammeImageRepository $programmeImageRepository,
        private readonly ParticipantRepository $participantRepository,
        private readonly DealService $dealService,
        private readonly TieCodeVisibility $tieCodeVisibility,
        private readonly EntryCodeVisibility $entryCodeVisibility,
    ) {
    }

    #[OA\Operation\Get(
        path: '/v3/programme/list',
        operationId: 'programme-api-list',
        summary: 'Lists the sections, places, subcamps and programmes of the event, with its enrolment window.',
        tags: ['event'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Sections, places, subcamps and programmes of the event.',
                content: new OA\Schema(ref: ProgrammeApiListDTO::class),
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
        ],
        security: [new OA\Security\Requirement('eventKey')],
    )]
    #[AcceptsApiClients(ApiClientType::Event)]
    public function list(Request $request, Response $response, Event $authorizedEvent): Response
    {
        return $this->getResponseWithJson($response, new ProgrammeApiListDTO(
            array_map(
                $this->presentSection(...),
                $this->programmeSectionRepository->findForEvent($authorizedEvent),
            ),
            array_map(
                $this->presentPlace(...),
                $this->programmePlaceRepository->findForEvent($authorizedEvent),
            ),
            $this->presentSubcamps($authorizedEvent),
            $this->presentProgrammes($request, $this->programmeRepository->findActiveForEvent($authorizedEvent)),
            $this->presentEnrolmentWindow($authorizedEvent),
        ));
    }

    #[OA\Operation\Get(
        path: '/v3/programme/occupancy',
        operationId: 'programme-api-occupancy',
        summary: 'Lists the capacity and the number of enrolments of every programme one can enrol in.',
        tags: ['event'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Capacity and number of enrolments of the programmes, in the order of the list.',
                content: new OA\Schema(ref: ProgrammeApiOccupancyDTO::class),
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
        ],
        security: [new OA\Security\Requirement('eventKey')],
    )]
    #[AcceptsApiClients(ApiClientType::Event)]
    public function occupancy(Response $response, Event $authorizedEvent): Response
    {
        $enrolmentCounts = $this->programmeEnrolmentRepository->countActiveByProgramme($authorizedEvent);
        $programmes = array_filter(
            $this->programmeRepository->findActiveForEvent($authorizedEvent),
            static fn (Programme $programme): bool => $programme->takesEnrolment(),
        );

        return $this->getResponseWithJson($response, new ProgrammeApiOccupancyDTO(array_map(
            static fn (Programme $programme): ProgrammeApiProgrammeOccupancyDTO
                => new ProgrammeApiProgrammeOccupancyDTO(
                    $programme->id,
                    $programme->capacity
                        ?? throw new LogicException('Programme that takes enrolment has no capacity'),
                    $enrolmentCounts[$programme->id] ?? 0,
                ),
            array_values($programmes),
        )));
    }

    #[OA\Operation\Get(
        path: '/v3/programme/enrolments',
        operationId: 'programme-api-enrolments',
        summary: 'Lists the paid participants of the event, each with the programmes they are enrolled in.',
        description: 'Only participants with their own login whose user is paid are listed. A participant without'
            . ' an enrolment is listed without programmes.',
        tags: ['event'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Paid participants, each with the identifiers of its programmes.',
                content: new OA\Schema(ref: ProgrammeApiEnrolmentsDTO::class),
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
        ],
        security: [new OA\Security\Requirement('eventKey')],
    )]
    #[AcceptsApiClients(ApiClientType::Event)]
    public function enrolments(Response $response, Event $authorizedEvent): Response
    {
        $programmeIds = $this->programmeEnrolmentRepository->findActiveProgrammeIdsByParticipant($authorizedEvent);

        return $this->getResponseWithJson($response, new ProgrammeApiEnrolmentsDTO(array_map(
            static fn (array $participant): ProgrammeApiParticipantEnrolmentsDTO
                => new ProgrammeApiParticipantEnrolmentsDTO(
                    $participant['id'],
                    $participant['role'],
                    $participant['subcamp'],
                    $programmeIds[$participant['id']] ?? [],
                ),
            $this->participantRepository->findPaidParticipantsForEnrolments($authorizedEvent),
        )));
    }

    #[OA\Operation\Get(
        path: '/v3/programme/participant/session',
        operationId: 'programme-api-participant-by-session',
        summary: 'Gets the participant of the device session, the programmes they are enrolled in, and the prices'
            . ' and orders of paid programmes.',
        tags: ['event'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The participant, the programmes they are enrolled in, autoenrolled ones excluded, and'
                    . ' their offers and orders.',
                content: new OA\Schema(ref: ProgrammeApiParticipantProgrammesDTO::class),
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
        ],
        security: [new OA\Security\Requirement(schemes: ['eventKey' => [], 'deviceSession' => []])],
    )]
    #[AcceptsApiClients(ApiClientType::Event)]
    public function participantBySession(
        Request $request,
        Response $response,
        Participant $sessionParticipant,
    ): Response {
        return $this->getResponseWithJson(
            $response,
            $this->presentParticipantProgrammes($request, $sessionParticipant),
        );
    }

    #[OA\Operation\Post(
        path: '/v3/programme/{programmeId}/enrol',
        operationId: 'programme-api-enrol',
        summary: 'Enrols the participant of the device session in a programme.',
        description: 'An open programme has no enrolment: this only adds it to the programmes of the participant, at'
            . ' any time before it starts. A programme with a price makes an order and holds the place until the'
            . ' order is paid or expires.',
        tags: ['event'],
        parameters: [
            new OA\Parameter\Path(
                name: 'programmeId',
                description: 'Identifier of a programme of the event.',
                schema: new OA\Schema(type: 'integer', minimum: 0),
            ),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: new OA\Schema(
                properties: [
                    new OA\Property(property: 'confirmedPrice', schema: new OA\Schema(
                        description: self::CONFIRMED_PRICE_DESCRIPTION,
                        type: 'integer',
                        minimum: 0,
                    )),
                ],
            ),
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'The participant is enrolled in the programme.',
                content: new OA\Schema(ref: ProgrammeApiOkDTO::class),
            ),
            new OA\Response(
                response: 400,
                description: 'The enrolment is refused. A malformed confirmedPrice answers plain text before any'
                    . ' error is checked. The error is the first that applies, in this order:'
                    . ' notPaid, closed, notFound, notPossible, started, wrongRole, wrongSubcamp,'
                    . ' alreadyEnrolled, conflict, full, priceNotConfirmed. notPaid: the participant has not paid.'
                    . ' closed: the enrolment window is not set or now is outside it, never for an open programme.'
                    . ' notFound: the event has no such programme or it is deleted.'
                    . ' notPossible: the programme is autoenrolled. started: the start of the programme is not in'
                    . ' the future. wrongRole and wrongSubcamp: the programme is not meant for the role or'
                    . ' subcamp of the participant.'
                    . ' alreadyEnrolled: the participant already has the programme. conflict: it overlaps with'
                    . ' a programme the participant has, and both have a capacity. full: no capacity is left.'
                    . ' priceNotConfirmed: confirmedPrice is not the current price for the participant.',
                content: [
                    new OA\MediaType(
                        mediaType: 'application/json',
                        schema: new OA\Schema(ref: ApiErrorDTO::class),
                    ),
                    new OA\MediaType(
                        mediaType: 'text/plain',
                        schema: new OA\Schema(type: 'string'),
                        example: 'Invalid confirmedPrice',
                    ),
                ],
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
        ],
        security: [new OA\Security\Requirement(schemes: ['eventKey' => [], 'deviceSession' => []])],
    )]
    #[AcceptsApiClients(ApiClientType::Event)]
    public function enrol(
        Request $request,
        Response $response,
        Participant $sessionParticipant,
        int $programmeId,
    ): Response {
        $body = $this->decodeBody($request);
        if ($this->hasInvalidConfirmedPrice($body)) {
            return $this->refuseMalformed($response, 'Invalid confirmedPrice');
        }

        $this->programmeEnrolmentService->enrol(
            $sessionParticipant,
            $programmeId,
            $this->findConfirmedPrice($body),
        );

        return $this->getResponseWithJson($response, new ProgrammeApiOkDTO(true));
    }

    #[OA\Operation\Post(
        path: '/v3/programme/{programmeId}/withdraw',
        operationId: 'programme-api-withdraw',
        summary: 'Withdraws the participant of the device session from a programme.',
        description: 'An open programme can be left at any time before it starts. Leaving a programme cancels its'
            . ' waiting order.',
        tags: ['event'],
        parameters: [
            new OA\Parameter\Path(
                name: 'programmeId',
                description: 'Identifier of a programme of the event.',
                schema: new OA\Schema(type: 'integer', minimum: 0),
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The participant is withdrawn from the programme.',
                content: new OA\Schema(ref: ProgrammeApiOkDTO::class),
            ),
            new OA\Response(
                response: 400,
                description: 'The withdrawal is refused. The error is the first that applies, in this order:'
                    . ' notPaid, closed, notFound, notPossible, started, notEnrolled, paidLocked. notPaid: the'
                    . ' participant has not paid.'
                    . ' closed: the enrolment window is not set or now is outside it, never for an open'
                    . ' programme. notFound: the event has no such programme or it is deleted. notPossible: the'
                    . ' programme is autoenrolled. started: the start of the programme is not in the future.'
                    . ' notEnrolled: the participant does not have the programme. paidLocked: the order of the'
                    . ' programme is paid or its money has already reached the bank, only the organizers can end the'
                    . ' enrolment.',
                content: new OA\Schema(ref: ApiErrorDTO::class),
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
        ],
        security: [new OA\Security\Requirement(schemes: ['eventKey' => [], 'deviceSession' => []])],
    )]
    #[AcceptsApiClients(ApiClientType::Event)]
    public function withdraw(Response $response, Participant $sessionParticipant, int $programmeId): Response
    {
        $this->programmeEnrolmentService->withdraw($sessionParticipant, $programmeId);

        return $this->getResponseWithJson($response, new ProgrammeApiOkDTO(true));
    }

    #[OA\Operation\Post(
        path: '/v3/programme/{programmeId}/swap',
        operationId: 'programme-api-swap',
        summary: 'Withdraws the participant of the device session from the listed programmes and enrols them in'
            . ' this one.',
        description: 'Both happen in one transaction. A refusal leaves every enrolment and order as it was. Leaving a'
            . ' programme cancels its waiting order, a programme with a price makes a new one.',
        tags: ['event'],
        parameters: [
            new OA\Parameter\Path(
                name: 'programmeId',
                description: 'Identifier of a programme of the event, the one to enrol in.',
                schema: new OA\Schema(type: 'integer', minimum: 0),
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\Schema(
                properties: [
                    new OA\Property(property: 'withdrawFrom', schema: new OA\Schema(
                        description: 'Identifiers of the programmes to withdraw from, whether or not they overlap'
                            . ' with the programme to enrol in.',
                        type: 'array',
                        items: new OA\Schema(type: 'integer', minimum: 1),
                        minItems: 1,
                        maxItems: self::SWAP_WITHDRAW_LIMIT,
                        uniqueItems: true,
                    )),
                    new OA\Property(property: 'confirmedPrice', schema: new OA\Schema(
                        description: self::CONFIRMED_PRICE_DESCRIPTION,
                        type: 'integer',
                        minimum: 0,
                    )),
                ],
                required: ['withdrawFrom'],
            ),
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'The participant is withdrawn from the listed programmes and enrolled in this one.',
                content: new OA\Schema(ref: ProgrammeApiOkDTO::class),
            ),
            new OA\Response(
                response: 400,
                description: 'The swap is refused. A malformed withdrawFrom or confirmedPrice answers plain text before'
                    . ' any error is checked. The error is the first that applies, in this order: notPaid, closed;'
                    . ' for the programme to enrol in notFound, notPossible, started, wrongRole, wrongSubcamp,'
                    . ' alreadyEnrolled; for each listed programme, in the order sent, notFound, notPossible,'
                    . ' started, notEnrolled, paidLocked; then conflict, full, priceNotConfirmed.'
                    . ' notPaid: the participant has not paid. closed:'
                    . ' the enrolment window is not set or now is outside it. notFound: the event has no such'
                    . ' programme or it is deleted. notPossible: the programme is autoenrolled. started: the start'
                    . ' of the programme is not in the future. wrongRole and wrongSubcamp: the programme is'
                    . ' not meant for the role or'
                    . ' subcamp of the participant. alreadyEnrolled: the participant already has the programme.'
                    . ' notEnrolled: the participant does not have the listed programme. paidLocked: the order of the'
                    . ' listed programme is paid or its money has already reached the bank, only the organizers can'
                    . ' end the enrolment. conflict: it overlaps'
                    . ' with a programme the participant has and did not list, and both have a capacity.'
                    . ' full: no capacity is left. priceNotConfirmed: confirmedPrice is not the current price for'
                    . ' the participant.',
                content: [
                    new OA\MediaType(
                        mediaType: 'application/json',
                        schema: new OA\Schema(ref: ApiErrorDTO::class),
                    ),
                    new OA\MediaType(
                        mediaType: 'text/plain',
                        schema: new OA\Schema(type: 'string'),
                        examples: [
                            new OA\Example(example: 'withdrawFrom', value: 'Invalid withdrawFrom'),
                            new OA\Example(example: 'confirmedPrice', value: 'Invalid confirmedPrice'),
                        ],
                    ),
                ],
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
        ],
        security: [new OA\Security\Requirement(schemes: ['eventKey' => [], 'deviceSession' => []])],
    )]
    #[AcceptsApiClients(ApiClientType::Event)]
    public function swap(
        Request $request,
        Response $response,
        Participant $sessionParticipant,
        int $programmeId,
    ): Response {
        $body = $this->decodeBody($request);
        $withdrawFromIds = $this->findWithdrawFromIds($body);
        if ($withdrawFromIds === null) {
            return $this->refuseMalformed($response, 'Invalid withdrawFrom');
        }

        if ($this->hasInvalidConfirmedPrice($body)) {
            return $this->refuseMalformed($response, 'Invalid confirmedPrice');
        }

        $this->programmeEnrolmentService->swap(
            $sessionParticipant,
            $programmeId,
            $withdrawFromIds,
            $this->findConfirmedPrice($body),
        );

        return $this->getResponseWithJson($response, new ProgrammeApiOkDTO(true));
    }

    #[OA\Operation\Get(
        path: '/v3/programme/{programmeId}/participants',
        operationId: 'programme-api-programme-participants',
        summary: 'Lists the identifiers of the participants who attend a programme of the event.',
        description: 'For an autoenrolled programme these are all participants it is meant for, for any other'
            . ' programme the participants with an enrolment.',
        tags: ['event'],
        parameters: [
            new OA\Parameter\Path(
                name: 'programmeId',
                description: 'Identifier of a programme of the event.',
                schema: new OA\Schema(type: 'integer', minimum: 0),
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Identifiers of the participants who attend the programme.',
                content: new OA\Schema(ref: ProgrammeApiParticipantIdsDTO::class),
            ),
            new OA\Response(
                response: 404,
                description: 'The event has no such programme or the programme is deleted, the body is empty.',
            ),
            new OA\Response(response: 401, ref: '#/components/responses/Unauthorized'),
        ],
        security: [new OA\Security\Requirement('eventKey')],
    )]
    #[AcceptsApiClients(ApiClientType::Event)]
    public function programmeParticipants(Response $response, Event $authorizedEvent, int $programmeId): Response
    {
        $programme = $this->programmeRepository->findActiveById($programmeId, $authorizedEvent);
        if ($programme === null) {
            return $response->withStatus(404);
        }

        return $this->getResponseWithJson(
            $response,
            new ProgrammeApiParticipantIdsDTO($this->findParticipantIds($programme)),
        );
    }

    private function decodeBody(Request $request): stdClass
    {
        // not getParsedJsonFromBody(): decoded to an array, the object {"0": 12} looks like the list [12]
        $body = json_decode((string)$request->getBody());

        return $body instanceof stdClass ? $body : new stdClass();
    }

    private function refuseMalformed(Response $response, string $reason): Response
    {
        $response->getBody()->write($reason);

        return $response->withStatus(400)->withHeader('Content-Type', 'text/plain');
    }

    private function hasInvalidConfirmedPrice(stdClass $body): bool
    {
        return property_exists($body, 'confirmedPrice') && $this->findConfirmedPrice($body) === null;
    }

    private function findConfirmedPrice(stdClass $body): ?int
    {
        $price = $body->confirmedPrice ?? null;

        return is_int($price) && $price >= 0 ? $price : null;
    }

    /**
     * @return list<int>|null
     */
    private function findWithdrawFromIds(stdClass $body): ?array
    {
        $values = $body->withdrawFrom ?? null;
        if (is_array($values) === false || $values === [] || count($values) > self::SWAP_WITHDRAW_LIMIT) {
            return null;
        }

        $ids = [];
        foreach ($values as $value) {
            if (is_int($value) === false || $value < 1 || in_array($value, $ids, true)) {
                return null;
            }

            $ids[] = $value;
        }

        return $ids;
    }

    /**
     * @return list<int>
     */
    private function findParticipantIds(Programme $programme): array
    {
        if ($programme->isAutoenrolled) {
            return $this->participantRepository->findParticipantIdsForAutoenrolledProgramme($programme);
        }

        return array_map(
            static fn (ProgrammeEnrolment $enrolment): int => $enrolment->participant->id,
            $this->programmeEnrolmentRepository->findActiveNotCancelledForProgramme($programme),
        );
    }

    private function presentParticipantProgrammes(
        Request $request,
        Participant $participant,
    ): ProgrammeApiParticipantProgrammesDTO {
        return new ProgrammeApiParticipantProgrammesDTO(
            $this->presentParticipant($request, $participant),
            $this->presentProgrammes($request, $this->programmeRepository->findActiveForParticipant($participant)),
            array_map($this->presentOffer(...), $this->programmeOrderService->findOffers($participant)),
            array_map($this->presentOrder(...), $this->programmeOrderService->findOrders($participant)),
        );
    }

    private function presentOffer(ProgrammeOffer $offer): ProgrammeApiOfferDTO
    {
        return new ProgrammeApiOfferDTO(
            $offer->programmeId,
            $offer->price->getTotal(),
            $offer->currency,
            $offer->price->payerPrice,
            $offer->price->memberPrice,
            $offer->price->memberCount,
            DateTimeUtils::formatAtom($offer->due),
        );
    }

    private function presentOrder(ProgrammeOrder $programmeOrder): ProgrammeApiOrderDTO
    {
        $status = $programmeOrder->order->getStatus();

        return new ProgrammeApiOrderDTO(
            $programmeOrder->programmeId,
            $status->value,
            $status === OrderStatus::Waiting ? $this->presentPayment($programmeOrder->order->payment) : null,
        );
    }

    private function presentPayment(Payment $payment): ProgrammeApiPaymentDTO
    {
        return new ProgrammeApiPaymentDTO(
            (int)$payment->price,
            $payment->currency,
            DateTimeUtils::formatAtom($payment->due),
            $payment->accountNumber,
            $payment->iban,
            $payment->swift,
            $payment->variableSymbol,
            $payment->constantSymbol,
            $payment->note,
            $payment->getQrPaymentString(),
        );
    }

    private function presentParticipant(Request $request, Participant $participant): ProgrammeApiParticipantDTO
    {
        $user = $participant->getUserButNotNull();

        return new ProgrammeApiParticipantDTO(
            $participant->id,
            $participant->nickname,
            $participant->role?->value,
            $participant->getGroupSubcamp(),
            $this->presentStatus($user->status),
            $this->findPersonalCode($participant),
            $this->findEntryCode($participant),
            $this->presentGroup($participant),
            $this->presentDeals($request, $participant),
        );
    }

    private function presentStatus(UserStatus $status): string
    {
        return match ($status) {
            UserStatus::Open, UserStatus::Closed, UserStatus::Approved, UserStatus::Paid => $status->value,
            UserStatus::WithoutRole, UserStatus::Cancelled => throw new LogicException(
                'Participant of a device session has user status ' . $status->value,
            ),
        };
    }

    private function findPersonalCode(Participant $participant): ?string
    {
        return $this->tieCodeVisibility->isShownTo($participant) ? $participant->tieCode : null;
    }

    private function findEntryCode(Participant $participant): ?string
    {
        return $this->entryCodeVisibility->isShownTo($participant)
            ? $participant->getQrParticipantInfoString()
            : null;
    }

    private function presentGroup(Participant $participant): ?ProgrammeApiGroupDTO
    {
        $leader = match (true) {
            $participant instanceof TroopLeader, $participant instanceof PatrolLeader => $participant,
            $participant instanceof TroopParticipant => $participant->troopLeader,
            $participant instanceof PatrolParticipant => $participant->patrolLeader,
            default => null,
        };
        $name = trim($leader->patrolName ?? '');
        if ($leader === null || $name === '') {
            return null;
        }

        $leaderName = $leader->getFullName();

        return new ProgrammeApiGroupDTO(
            $leader instanceof TroopLeader ? ProgrammeApiGroupDTO::KIND_TROOP : ProgrammeApiGroupDTO::KIND_PATROL,
            $name,
            $leader === $participant || $leaderName === '' ? null : $leaderName,
            $leader === $participant ? null : $leader->telephoneNumber,
        );
    }

    /**
     * @return list<ProgrammeApiDealDTO>
     */
    private function presentDeals(Request $request, Participant $participant): array
    {
        return array_map(
            fn (ParticipantDeal $deal): ProgrammeApiDealDTO => new ProgrammeApiDealDTO(
                $deal->slug,
                $this->translator->trans('deal.' . $deal->slug),
                $deal->isDone,
                $deal->link,
            ),
            $this->dealService->getOfferedDeals($participant, $this->getPublicBaseUrl($request)),
        );
    }

    /**
     * @return list<ProgrammeApiSubcampDTO>
     */
    private function presentSubcamps(Event $event): array
    {
        $subcamps = [];
        foreach ($event->getEventType()->getSubcampOptions() as $code => $labelKey) {
            $subcamps[] = new ProgrammeApiSubcampDTO($code, $this->translator->trans($labelKey));
        }

        return $subcamps;
    }

    /**
     * @param list<Programme> $programmes
     * @return list<ProgrammeApiProgrammeDTO>
     */
    private function presentProgrammes(Request $request, array $programmes): array
    {
        $imagesByProgramme = $this->programmeImageRepository->findForProgrammes($programmes);
        $router = $this->getRouter($request);
        $imageBaseUri = $this->getPublicUri($request);
        $presentImage = static fn (ProgrammeImage $image): ProgrammeApiImageDTO => new ProgrammeApiImageDTO(
            $router->fullUrlFor($imageBaseUri, 'programme-api-image', ['filename' => $image->filename]),
            $router->fullUrlFor($imageBaseUri, 'programme-api-image-thumb', ['filename' => $image->filename]),
            $image->alt,
        );

        return array_map(
            fn (Programme $programme): ProgrammeApiProgrammeDTO => $this->presentProgramme(
                $programme,
                array_map($presentImage, $imagesByProgramme[$programme->id] ?? []),
            ),
            $programmes,
        );
    }

    /**
     * @param list<ProgrammeApiImageDTO> $images
     */
    private function presentProgramme(Programme $programme, array $images): ProgrammeApiProgrammeDTO
    {
        return new ProgrammeApiProgrammeDTO(
            $programme->id,
            $programme->name,
            $programme->section->id,
            $programme->description,
            $programme->getPlaceName(),
            $programme->programmePlace?->id,
            DateTimeUtils::formatAtom($programme->start),
            DateTimeUtils::formatAtom($programme->end),
            $programme->isAutoenrolled,
            $programme->isOpen(),
            $this->programmePricing->isPaid($programme),
            array_map(
                static fn (ParticipantRole $role): string => $role->value,
                $programme->roles,
            ),
            $programme->subcamps,
            $images,
        );
    }

    private function presentPlace(ProgrammePlace $place): ProgrammeApiPlaceDTO
    {
        return new ProgrammeApiPlaceDTO(
            $place->id,
            $place->name,
            $place->lat === null ? null : (float)$place->lat,
            $place->lng === null ? null : (float)$place->lng,
        );
    }

    private function presentEnrolmentWindow(Event $event): ProgrammeApiEnrolmentWindowDTO
    {
        $start = $event->programmeEnrolmentStart;
        $end = $event->programmeEnrolmentEnd;

        return new ProgrammeApiEnrolmentWindowDTO(
            $start === null ? null : DateTimeUtils::formatAtom($start),
            $end === null ? null : DateTimeUtils::formatAtom($end),
        );
    }

    private function presentSection(ProgrammeSection $section): ProgrammeApiSectionDTO
    {
        return new ProgrammeApiSectionDTO(
            $section->id,
            $section->name,
            $section->description,
            $section->isRequired,
        );
    }
}
