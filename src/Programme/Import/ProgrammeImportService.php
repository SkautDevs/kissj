<?php

declare(strict_types=1);

namespace kissj\Programme\Import;

use DateTimeImmutable;
use kissj\Application\DateTimeUtils;
use kissj\Event\Event;
use kissj\Participant\ParticipantRole;
use kissj\Programme\Place\ProgrammePlace;
use kissj\Programme\Place\ProgrammePlaceRepository;
use kissj\Programme\Place\ProgrammePlaceService;
use kissj\Programme\ProgrammeData;
use kissj\Programme\ProgrammeRepository;
use kissj\Programme\ProgrammeSection;
use kissj\Programme\ProgrammeSectionRepository;
use kissj\Programme\ProgrammeService;
use kissj\User\User;
use League\Csv\EscapeFormula;
use League\Csv\Reader;
use LogicException;
use Psr\Log\LoggerInterface;

readonly class ProgrammeImportService
{
    private const string ISO_DATETIME = '~^(\d{4})-(\d{1,2})-(\d{1,2})(?:T|\s+)(\d{1,2}):(\d{2})(?::(\d{2}))?$~';
    private const string CZECH_DATETIME = '~^(\d{1,2})\.\s*(\d{1,2})\.\s*(\d{4})\s+(\d{1,2}):(\d{2})(?::(\d{2}))?$~';
    private const string ID_PATTERN = '/^[1-9][0-9]*$/';
    private const int MAX_DB_INT = 2147483647;

    public function __construct(
        private ProgrammeRepository $programmeRepository,
        private ProgrammeSectionRepository $programmeSectionRepository,
        private ProgrammePlaceRepository $programmePlaceRepository,
        private ProgrammePlaceService $programmePlaceService,
        private ProgrammeService $programmeService,
        private LoggerInterface $logger,
    ) {
    }

    public function preview(Event $event, string $pasted): ProgrammeImportPreview
    {
        $text = preg_replace(
            '/^(?:[ \t]*\n)+/',
            '',
            str_replace(["\r\n", "\r"], "\n", $this->withoutBom($pasted)),
        ) ?? throw new LogicException('Leading blank lines pattern failed');
        $headerLine = explode("\n", $text, 2)[0];

        $records = Reader::fromString($text);
        $records->setDelimiter($this->detectDelimiter($headerLine));
        $records->setEscape('');

        $rows = [];
        foreach ($records->getRecords() as $offset => $record) {
            $rows[(int)$offset] = $this->cleanCells($record);
        }

        if (($rows[0] ?? null) !== ProgrammeListRow::HEADER) {
            return new ProgrammeImportPreview(
                [new ProgrammeImportProblem(1, ProgrammeImportProblemType::InvalidHeader, $headerLine)],
                [],
                [],
                0,
                [],
                $this->fingerprintOf([], [], []),
            );
        }
        unset($rows[0]);

        $subcampCodes = array_keys($event->eventType->getSubcampOptions());
        $storedProgrammes = [];
        $storedRows = [];
        foreach ($this->programmeRepository->findActiveForEvent($event) as $programme) {
            $storedProgrammes[$programme->id] = $programme;
            $storedRows[$programme->id] = ProgrammeListRow::fromProgramme($programme, $subcampCodes);
        }
        $sections = $this->programmeSectionRepository->findForEvent($event);

        $problems = [];
        $pendingCreates = [];
        $updates = [];
        $unchangedCount = 0;
        $seenIds = [];
        foreach ($rows as $offset => $cells) {
            $rowNumber = $offset + 1;
            if (array_filter($cells, static fn (string $cell): bool => $cell !== '') === []) {
                continue;
            }

            if (count($cells) !== count(ProgrammeListRow::HEADER)) {
                $problems[] = new ProgrammeImportProblem(
                    $rowNumber,
                    ProgrammeImportProblemType::WrongCellCount,
                    (string)count($cells),
                );

                continue;
            }

            $rowProblems = [
                ...$this->findIdProblems($rowNumber, $cells[0], $storedRows, $seenIds),
                ...$this->findValueProblems($rowNumber, $cells, $sections, $storedRows, $subcampCodes),
            ];
            if (preg_match(self::ID_PATTERN, $cells[0]) === 1) {
                $seenIds[(int)$cells[0]] = true;
            }
            if ($rowProblems !== []) {
                array_push($problems, ...$rowProblems);

                continue;
            }

            $values = $this->buildListRow($cells, $sections, $storedRows, $subcampCodes);
            $id = $values->id;
            if ($id === null) {
                $pendingCreates[] = new ProgrammeImportRow($rowNumber, $values, null, []);

                continue;
            }

            $values = $values->keepingStoredTimes($storedRows[$id]);
            $changes = $values->changesFrom($storedRows[$id]);
            if ($changes === []) {
                $unchangedCount++;

                continue;
            }

            $updates[] = new ProgrammeImportRow(
                $rowNumber,
                $values,
                $storedProgrammes[$id],
                $changes,
            );
        }

        $duplicateProblems = $this->findDuplicateProblems($pendingCreates, $updates, $storedRows);
        $problems = [...$problems, ...$duplicateProblems];
        $duplicateRowNumbers = array_map(
            static fn (ProgrammeImportProblem $problem): int => $problem->rowNumber,
            $duplicateProblems,
        );
        $creates = array_values(array_filter(
            $pendingCreates,
            static fn (ProgrammeImportRow $row): bool => in_array(
                $row->rowNumber,
                $duplicateRowNumbers,
                true,
            ) === false,
        ));
        usort(
            $problems,
            static fn (ProgrammeImportProblem $a, ProgrammeImportProblem $b): int => $a->rowNumber <=> $b->rowNumber,
        );

        $newPlaceNames = $this->findNewPlaceNames($event, [...$creates, ...$updates]);

        return new ProgrammeImportPreview(
            $problems,
            $creates,
            $updates,
            $unchangedCount,
            $newPlaceNames,
            $this->fingerprintOf($creates, $updates, $newPlaceNames),
        );
    }

    /**
     * @param list<ProgrammeImportRow> $creates
     * @param list<ProgrammeImportRow> $updates
     * @param list<string> $newPlaceNames
     */
    private function fingerprintOf(array $creates, array $updates, array $newPlaceNames): string
    {
        return sha1(json_encode([
            array_map(
                static fn (ProgrammeImportRow $row): array => $row->values->toCells(),
                $creates,
            ),
            array_map(
                static fn (ProgrammeImportRow $row): array => [
                    $row->values->id,
                    $row->values->toCells(),
                    array_map(
                        static fn (ProgrammeImportChange $change): array => [
                            $change->field,
                            $change->old,
                            $change->new,
                        ],
                        $row->changes,
                    ),
                ],
                $updates,
            ),
            $newPlaceNames,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<ProgrammeImportRow> $pendingCreates
     * @param list<ProgrammeImportRow> $updates
     * @param array<int, ProgrammeListRow> $storedRows
     * @return list<ProgrammeImportProblem>
     */
    private function findDuplicateProblems(array $pendingCreates, array $updates, array $storedRows): array
    {
        $rowsAfterImport = $storedRows;
        foreach ($updates as $update) {
            $rowsAfterImport[$update->values->id ?? throw new LogicException('Update row has no id')] = $update->values;
        }

        $problems = [];
        $acceptedCreates = [];
        foreach ($pendingCreates as $pendingCreate) {
            $existingId = $this->findSameStoredProgrammeId($pendingCreate->values, $rowsAfterImport);
            if ($existingId !== null) {
                $problems[] = new ProgrammeImportProblem(
                    $pendingCreate->rowNumber,
                    ProgrammeImportProblemType::AlreadyExists,
                    '#' . $existingId,
                );

                continue;
            }

            $earlier = $this->findSameEarlierCreate($pendingCreate->values, $acceptedCreates);
            if ($earlier !== null) {
                $problems[] = new ProgrammeImportProblem(
                    $pendingCreate->rowNumber,
                    ProgrammeImportProblemType::DuplicateInPaste,
                    (string)$earlier->rowNumber,
                );

                continue;
            }

            $acceptedCreates[] = $pendingCreate;
        }

        return $problems;
    }

    public function apply(Event $event, string $pasted, User $user): ProgrammeImportPreview
    {
        $preview = $this->preview($event, $pasted);
        if ($preview->canApply() === false) {
            return $preview;
        }

        $this->programmeRepository->transactional(function () use ($event, $preview): void {
            foreach ($preview->updates as $row) {
                $this->programmeService->updateProgramme(
                    $row->programme ?? throw new LogicException('Update row has no programme'),
                    $this->toProgrammeData($event, $row),
                );
            }
            foreach ($preview->creates as $row) {
                $this->programmeService->createProgramme($event, $this->toProgrammeData($event, $row));
            }
        });

        $this->logger->info('Applied programme import', [
            'createdCount' => count($preview->creates),
            'updatedCount' => count($preview->updates),
            'userId' => $user->id,
        ]);

        return $preview;
    }

    private function toProgrammeData(Event $event, ProgrammeImportRow $row): ProgrammeData
    {
        return $row->values->toProgrammeData($this->findOrCreatePlace($event, $row->values->placeName));
    }

    private function findOrCreatePlace(Event $event, string $placeName): ?ProgrammePlace
    {
        return $placeName === '' ? null : $this->programmePlaceService->findOrCreateByName($event, $placeName);
    }

    private function withoutBom(string $text): string
    {
        return str_starts_with($text, "\u{FEFF}") ? substr($text, strlen("\u{FEFF}")) : $text;
    }

    private function detectDelimiter(string $headerLine): string
    {
        if (str_contains($headerLine, "\t")) {
            return "\t";
        }

        return str_contains($headerLine, ';') ? ';' : ',';
    }

    /**
     * @param array<mixed> $record
     * @return list<string>
     */
    private function cleanCells(array $record): array
    {
        $cells = array_values(array_map(
            static fn (mixed $cell): string => is_string($cell) ? trim($cell) : '',
            (new EscapeFormula())->unescapeRecord($record),
        ));
        $extraCells = array_slice($cells, count(ProgrammeListRow::HEADER));
        if (array_filter($extraCells, static fn (string $cell): bool => $cell !== '') !== []) {
            return $cells;
        }

        return array_slice($cells, 0, count(ProgrammeListRow::HEADER));
    }

    /**
     * @param array<int, ProgrammeListRow> $storedRows
     * @param array<int, true> $seenIds
     * @return list<ProgrammeImportProblem>
     */
    private function findIdProblems(int $rowNumber, string $idCell, array $storedRows, array $seenIds): array
    {
        if ($idCell === '') {
            return [];
        }

        if (preg_match(self::ID_PATTERN, $idCell) !== 1) {
            return [new ProgrammeImportProblem($rowNumber, ProgrammeImportProblemType::InvalidId, $idCell)];
        }

        $id = (int)$idCell;
        if (isset($storedRows[$id]) === false) {
            return [new ProgrammeImportProblem($rowNumber, ProgrammeImportProblemType::UnknownId, $idCell)];
        }

        if (isset($seenIds[$id])) {
            return [new ProgrammeImportProblem($rowNumber, ProgrammeImportProblemType::DuplicateId, $idCell)];
        }

        return [];
    }

    /**
     * @param list<string> $cells
     * @param list<ProgrammeSection> $sections
     * @param array<int, ProgrammeListRow> $storedRows
     * @param list<string> $subcampCodes
     * @return list<ProgrammeImportProblem>
     */
    private function findValueProblems(
        int $rowNumber,
        array $cells,
        array $sections,
        array $storedRows,
        array $subcampCodes,
    ): array {
        $problems = [];
        if ($cells[1] === '') {
            $problems[] = new ProgrammeImportProblem($rowNumber, ProgrammeImportProblemType::MissingName, '');
        }

        $matchingSectionCount = count($this->findSectionsForRow($sections, $cells, $storedRows));
        if ($matchingSectionCount === 0) {
            $problems[] = new ProgrammeImportProblem($rowNumber, ProgrammeImportProblemType::UnknownSection, $cells[3]);
        }
        if ($matchingSectionCount > 1) {
            $problems[] = new ProgrammeImportProblem(
                $rowNumber,
                ProgrammeImportProblemType::AmbiguousSection,
                $cells[3],
            );
        }

        $start = $this->parseDateTime($cells[5]);
        $end = $this->parseDateTime($cells[6]);
        if ($start === null) {
            $problems[] = new ProgrammeImportProblem($rowNumber, ProgrammeImportProblemType::InvalidStart, $cells[5]);
        }
        if ($end === null) {
            $problems[] = new ProgrammeImportProblem($rowNumber, ProgrammeImportProblemType::InvalidEnd, $cells[6]);
        }
        if ($start !== null && $end !== null && $end <= $start) {
            $problems[] = new ProgrammeImportProblem($rowNumber, ProgrammeImportProblemType::EndNotAfterStart, '');
        }

        if ($this->parseCapacity($cells[7]) === null) {
            $problems[] = new ProgrammeImportProblem(
                $rowNumber,
                ProgrammeImportProblemType::InvalidCapacity,
                $cells[7],
            );
        }

        if ($cells[8] !== '0' && $cells[8] !== '1') {
            $problems[] = new ProgrammeImportProblem(
                $rowNumber,
                ProgrammeImportProblemType::InvalidAutoenrolled,
                $cells[8],
            );
        }

        foreach ($this->findUnknownRoleCodes($cells[9]) as $code) {
            $problems[] = new ProgrammeImportProblem($rowNumber, ProgrammeImportProblemType::UnknownRole, $code);
        }

        foreach (array_diff($this->splitCodes($cells[10]), $subcampCodes) as $code) {
            $problems[] = new ProgrammeImportProblem($rowNumber, ProgrammeImportProblemType::UnknownSubcamp, $code);
        }

        return $problems;
    }

    /**
     * @param list<string> $cells
     * @param list<ProgrammeSection> $sections
     * @param array<int, ProgrammeListRow> $storedRows
     * @param list<string> $subcampCodes
     */
    private function buildListRow(
        array $cells,
        array $sections,
        array $storedRows,
        array $subcampCodes,
    ): ProgrammeListRow {
        return new ProgrammeListRow(
            $cells[0] === '' ? null : (int)$cells[0],
            $cells[1],
            $cells[2],
            $this->findSectionsForRow($sections, $cells, $storedRows)[0]
            ?? throw new LogicException('Validated section is missing'),
            $cells[4],
            $this->parseDateTime($cells[5]) ?? throw new LogicException('Validated start is missing'),
            $this->parseDateTime($cells[6]) ?? throw new LogicException('Validated end is missing'),
            $this->parseCapacity($cells[7]) ?? throw new LogicException('Validated capacity is missing'),
            $cells[8] === '1',
            ProgrammeListRow::canonicalRoles($this->parseKnownRoles($cells[9])),
            ProgrammeListRow::canonicalSubcamps($this->splitCodes($cells[10]), $subcampCodes),
        );
    }

    /**
     * @param list<ProgrammeSection> $sections
     * @param list<string> $cells
     * @param array<int, ProgrammeListRow> $storedRows
     * @return list<ProgrammeSection>
     */
    private function findSectionsForRow(array $sections, array $cells, array $storedRows): array
    {
        $matching = $this->findSections($sections, $cells[3]);
        if (count($matching) < 2 || preg_match(self::ID_PATTERN, $cells[0]) !== 1) {
            return $matching;
        }

        $storedSectionId = ($storedRows[(int)$cells[0]] ?? null)?->section->id;

        $storedSectionMatches = array_values(array_filter(
            $matching,
            static fn (ProgrammeSection $section): bool => $section->id === $storedSectionId,
        ));

        return $storedSectionMatches === [] ? $matching : $storedSectionMatches;
    }

    /**
     * @param list<ProgrammeSection> $sections
     * @return list<ProgrammeSection>
     */
    private function findSections(array $sections, string $label): array
    {
        return array_values(array_filter(
            $sections,
            static fn (ProgrammeSection $section): bool => trim($section->getLabel()) === $label,
        ));
    }

    private function parseDateTime(string $cell): ?DateTimeImmutable
    {
        if (preg_match(self::ISO_DATETIME, $cell, $matches) === 1) {
            [, $year, $month, $day, $hour, $minute] = $matches;
        } elseif (preg_match(self::CZECH_DATETIME, $cell, $matches) === 1) {
            [, $day, $month, $year, $hour, $minute] = $matches;
        } else {
            return null;
        }

        $second = (int)($matches[6] ?? 0);
        if (
            checkdate((int)$month, (int)$day, (int)$year) === false
            || (int)$hour > 23
            || (int)$minute > 59
            || $second > 59
        ) {
            return null;
        }

        return DateTimeUtils::getDateTime()
            ->setDate((int)$year, (int)$month, (int)$day)
            ->setTime((int)$hour, (int)$minute);
    }

    private function parseCapacity(string $cell): ?int
    {
        $capacity = filter_var(
            $cell,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1, 'max_range' => self::MAX_DB_INT]],
        );

        return $capacity === false ? null : $capacity;
    }

    /**
     * @return list<string>
     */
    private function splitCodes(string $cell): array
    {
        return array_values(array_unique(array_filter(
            array_map(trim(...), explode(',', $cell)),
            static fn (string $code): bool => $code !== '',
        )));
    }

    /**
     * @return list<string>
     */
    private function findUnknownRoleCodes(string $cell): array
    {
        return array_values(array_filter(
            $this->splitCodes($cell),
            static fn (string $code): bool => ParticipantRole::tryFrom($code) === null,
        ));
    }

    /**
     * @return list<ParticipantRole>
     */
    private function parseKnownRoles(string $cell): array
    {
        return array_values(array_filter(array_map(
            ParticipantRole::tryFrom(...),
            $this->splitCodes($cell),
        )));
    }

    /**
     * @param array<int, ProgrammeListRow> $storedRows
     */
    private function findSameStoredProgrammeId(ProgrammeListRow $values, array $storedRows): ?int
    {
        foreach ($storedRows as $id => $stored) {
            if ($values->isSameProgrammeAs($stored)) {
                return $id;
            }
        }

        return null;
    }

    /**
     * @param list<ProgrammeImportRow> $creates
     */
    private function findSameEarlierCreate(ProgrammeListRow $values, array $creates): ?ProgrammeImportRow
    {
        foreach ($creates as $create) {
            if ($values->isSameProgrammeAs($create->values)) {
                return $create;
            }
        }

        return null;
    }

    /**
     * @param list<ProgrammeImportRow> $rows
     * @return list<string>
     */
    private function findNewPlaceNames(Event $event, array $rows): array
    {
        $placeNames = array_unique(array_filter(
            array_map(static fn (ProgrammeImportRow $row): string => $row->values->placeName, $rows),
            static fn (string $placeName): bool => $placeName !== '',
        ));

        return array_values(array_filter(
            $placeNames,
            fn (string $placeName): bool => $this->programmePlaceRepository->findForEventByName(
                $event,
                $placeName,
            ) === null,
        ));
    }
}
