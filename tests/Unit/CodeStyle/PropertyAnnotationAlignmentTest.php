<?php

declare(strict_types=1);

namespace Tests\Unit\CodeStyle;

use LogicException;
use PHPUnit\Framework\TestCase;
use Tests\Support\ProjectFiles;

class PropertyAnnotationAlignmentTest extends TestCase
{
    private const string PROPERTY_TAG = '/^\s*\* @(?:phpstan-)?property(?:-read|-write)?\s+/';

    public function testPropertyAnnotationsOfOneDocblockStartInTheSameColumns(): void
    {
        $paths = [
            ...ProjectFiles::withExtension('src', 'php'),
            ...ProjectFiles::withExtension('tests', 'php'),
        ];

        $hits = [];
        foreach ($paths as $path) {
            if (str_contains($path, '/tests/temp/')) {
                continue;
            }

            $lines = file($path);
            if ($lines === false) {
                throw new LogicException('Cannot read ' . $path);
            }

            $hits = [...$hits, ...$this->findMisalignedLines($path, $lines)];
        }

        self::assertSame(
            [],
            $hits,
            'pad the tag and the type so that the types and the variables of one docblock start in the same column',
        );
    }

    /**
     * @param array<int, string> $lines
     * @return list<string>
     */
    private function findMisalignedLines(string $path, array $lines): array
    {
        $hits = [];
        $columnsByLine = [];
        foreach ($lines as $index => $line) {
            if (preg_match(self::PROPERTY_TAG, $line, $matches) === 1) {
                $columnsByLine[$index + 1] = strlen($matches[0]) . ':' . strpos($line, '$');

                continue;
            }

            if (str_contains($line, '*/')) {
                $hits = [...$hits, ...$this->findLinesOffTheUsualColumns($path, $columnsByLine)];
                $columnsByLine = [];
            }
        }

        return $hits;
    }

    /**
     * @param array<int, string> $columnsByLine
     * @return list<string>
     */
    private function findLinesOffTheUsualColumns(string $path, array $columnsByLine): array
    {
        $counts = array_count_values($columnsByLine);
        arsort($counts);
        $usualColumns = (string)array_key_first($counts);

        return array_map(
            fn (int $line): string => $path . ':' . $line,
            array_keys(array_filter(
                $columnsByLine,
                fn (string $columns): bool => $columns !== $usualColumns,
            )),
        );
    }
}
