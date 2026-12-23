<?php

declare(strict_types=1);

namespace kissj\Api;

use FilesystemIterator;
use LogicException;
use OpenApi\Builder;
use OpenApi\Loggers\CollectingLogger;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Yaml\Yaml;

class OpenApiGenerator
{
    public const string FILE = __DIR__ . '/../../api/openapi.yaml';
    private const int MAX_LINE_LENGTH = 120;

    public function generate(): string
    {
        return $this->build(array_values(array_filter(
            $this->phpFilesIn(__DIR__ . '/..'),
            static fn (string $path): bool => str_contains($path, '/migrations/') === false,
        )));
    }

    /**
     * @param list<string> $sources files or directories
     */
    public function build(array $sources): string
    {
        $logger = new CollectingLogger();
        $result = (new Builder($logger))
            ->setVersion('3.1.0')
            ->addSource($sources)
            ->build();

        $problems = array_column(
            array_filter(
                $logger->entries(),
                static fn (array $entry): bool => in_array($entry['level'], ['warning', 'error'], true),
            ),
            'message',
        );

        if ($result->isValid() === false && $problems === []) {
            throw new LogicException('OpenAPI generation failed: the result is invalid and no problem was logged');
        }

        if ($problems !== []) {
            throw new LogicException('OpenAPI generation failed: ' . implode('; ', $problems));
        }

        return $this->foldLongTexts($result->toYaml());
    }

    /**
     * The YAML dumper writes every text on one line. A folded block (>-) reads as the same text: each line break
     * in it stands for one space.
     */
    private function foldLongTexts(string $yaml): string
    {
        $lines = [];
        foreach (explode("\n", $yaml) as $line) {
            $lines[] = strlen($line) > self::MAX_LINE_LENGTH ? $this->foldText($line) : $line;
        }

        return implode("\n", $lines);
    }

    private function foldText(string $line): string
    {
        if (preg_match('/^( *)(description|summary): (.+)$/', $line, $matches) !== 1) {
            return $line;
        }

        [, $indent, $key, $scalar] = $matches;
        $text = Yaml::parse($scalar);
        // a folded block cannot hold these without a change of the text
        if (is_string($text) === false || trim($text) !== $text || preg_match('/  |[[:cntrl:]]/', $text) === 1) {
            return $line;
        }

        $textIndent = $indent . '  ';

        return $indent . $key . ": >-\n" . $textIndent
            . wordwrap($text, self::MAX_LINE_LENGTH - strlen($textIndent), "\n" . $textIndent);
    }

    /**
     * @return list<string>
     */
    private function phpFilesIn(string $directory): array
    {
        $paths = [];
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        );
        foreach ($files as $file) {
            if ($file instanceof SplFileInfo && $file->getExtension() === 'php') {
                $paths[] = $file->getPathname();
            }
        }

        sort($paths);

        return $paths;
    }
}
