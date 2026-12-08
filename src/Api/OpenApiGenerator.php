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

class OpenApiGenerator
{
    public const string FILE = __DIR__ . '/../../api/openapi.yaml';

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

        return $result->toYaml();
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
