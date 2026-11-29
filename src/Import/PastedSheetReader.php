<?php

declare(strict_types=1);

namespace kissj\Import;

use League\Csv\EscapeFormula;
use League\Csv\Reader;
use LogicException;

readonly class PastedSheetReader
{
    public function read(string $pasted, int $columnCount): PastedSheet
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
            $rows[(int)$offset] = $this->cleanCells($record, $columnCount);
        }

        return new PastedSheet($headerLine, $rows);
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
    private function cleanCells(array $record, int $columnCount): array
    {
        $cells = array_values(array_map(
            static fn (mixed $cell): string => is_string($cell) ? trim($cell) : '',
            (new EscapeFormula())->unescapeRecord($record),
        ));
        $extraCells = array_slice($cells, $columnCount);
        if (array_filter($extraCells, static fn (string $cell): bool => $cell !== '') !== []) {
            return $cells;
        }

        return array_slice($cells, 0, $columnCount);
    }
}
