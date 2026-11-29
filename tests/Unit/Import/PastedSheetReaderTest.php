<?php

declare(strict_types=1);

namespace Tests\Unit\Import;

use kissj\Import\PastedSheetReader;
use PHPUnit\Framework\TestCase;

class PastedSheetReaderTest extends TestCase
{
    public function testReadsBomAndTabPasteWithWindowsLineEndings(): void
    {
        $sheet = (new PastedSheetReader())->read("\u{FEFF}id\tname\r\n1\tAlpha\r\n2\tBeta", 2);

        self::assertSame("id\tname", $sheet->headerLine);
        self::assertSame([0 => ['id', 'name'], 1 => ['1', 'Alpha'], 2 => ['2', 'Beta']], $sheet->rows);
    }

    public function testReadsSemicolonPaste(): void
    {
        $sheet = (new PastedSheetReader())->read("id;name\n1;Alpha, Beta", 2);

        self::assertSame([0 => ['id', 'name'], 1 => ['1', 'Alpha, Beta']], $sheet->rows);
    }

    public function testReadsCommaPaste(): void
    {
        $sheet = (new PastedSheetReader())->read("id,name\n1, Alpha ", 2);

        self::assertSame([0 => ['id', 'name'], 1 => ['1', 'Alpha']], $sheet->rows);
    }

    public function testDropsLeadingBlankLines(): void
    {
        $sheet = (new PastedSheetReader())->read("\n  \n\nid,name\n1,Alpha", 2);

        self::assertSame('id,name', $sheet->headerLine);
        self::assertSame([0 => ['id', 'name'], 1 => ['1', 'Alpha']], $sheet->rows);
    }

    public function testUnescapesFormulaCell(): void
    {
        $sheet = (new PastedSheetReader())->read("id,name\n1,'=SUM(A1)", 2);

        self::assertSame('=SUM(A1)', $sheet->rows[1][1]);
    }

    public function testCutsEmptyExtraCellsAndKeepsNonEmptyOnes(): void
    {
        $sheet = (new PastedSheetReader())->read("id,name,,\n1,Alpha,,\n2,Beta,,x", 2);

        self::assertSame(['id', 'name'], $sheet->rows[0]);
        self::assertSame(['1', 'Alpha'], $sheet->rows[1]);
        self::assertSame(['2', 'Beta', '', 'x'], $sheet->rows[2]);
    }
}
