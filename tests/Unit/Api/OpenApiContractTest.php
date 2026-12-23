<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use kissj\Api\OpenApiGenerator;
use LogicException;
use OpenApi\Spec as OA;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\ProjectFiles;
use Tests\Unit\Api\Fixture\LongDescription\LongDescriptionController;
use Tests\Unit\Api\Fixture\UndocumentedProperty\UndocumentedPropertyDTO;

class OpenApiContractTest extends TestCase
{
    public function testCommittedContractIsFresh(): void
    {
        self::assertSame(
            (new OpenApiGenerator())->generate(),
            file_get_contents(OpenApiGenerator::FILE),
            'api/openapi.yaml is stale, run: composer openapi',
        );
    }

    public function testGenerationFailsOnAnUnresolvableReference(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('matches no component');

        (new OpenApiGenerator())->build([__DIR__ . '/Fixture/BrokenRef']);
    }

    public function testContractHasNoLongLine(): void
    {
        $longLines = array_filter(
            explode("\n", (new OpenApiGenerator())->generate()),
            static fn (string $line): bool => strlen($line) > 120,
        );

        self::assertSame([], $longLines);
    }

    public function testLongDescriptionIsFoldedWithoutAChangeOfItsText(): void
    {
        $yaml = (new OpenApiGenerator())->build([__DIR__ . '/Fixture/LongDescription']);

        self::assertStringContainsString("description: >-\n", $yaml);
        self::assertStringContainsString("description: 'Short: one line.'\n", $yaml);
        self::assertSame(
            [
                'openapi' => '3.1.0',
                'info' => ['title' => 'Long descriptions', 'version' => '1.0.0'],
                'paths' => ['/long' => ['get' => [
                    'operationId' => 'long',
                    'responses' => [
                        200 => ['description' => LongDescriptionController::LONG],
                        403 => ['description' => LongDescriptionController::DOUBLE_SPACE],
                        404 => ['description' => 'Short: one line.'],
                    ],
                ]]],
            ],
            Yaml::parse($yaml),
        );
    }

    public function testEverySchemaPropertyIsDocumented(): void
    {
        $undocumented = $this->undocumentedProperties(ProjectFiles::withExtension('src', 'php'));

        self::assertSame([], $undocumented, 'Properties without #[OA\Property]');
    }

    public function testPropertyGuardReportsAnUndocumentedProperty(): void
    {
        $undocumented = $this->undocumentedProperties(
            ProjectFiles::withExtension('tests/Unit/Api/Fixture/UndocumentedProperty', 'php'),
        );

        self::assertSame([UndocumentedPropertyDTO::class . '::$missing'], $undocumented);
    }

    /**
     * @param list<string> $paths
     * @return list<string>
     */
    private function undocumentedProperties(array $paths): array
    {
        $checked = 0;
        $undocumented = [];
        foreach ($this->schemaClasses($paths) as $class) {
            $checked++;
            foreach ($class->getProperties() as $property) {
                if ($property->isPublic() && $property->getAttributes(OA\Property::class) === []) {
                    $undocumented[] = $class->getName() . '::$' . $property->getName();
                }
            }
        }

        self::assertGreaterThan(0, $checked);

        return $undocumented;
    }

    /**
     * @param list<string> $paths
     * @return list<ReflectionClass<object>>
     */
    private function schemaClasses(array $paths): array
    {
        $classes = [];
        foreach ($paths as $path) {
            if (str_contains($path, '/migrations/')) {
                continue;
            }

            $class = $this->classDeclaredIn($path);
            if ($class !== null && $class->getAttributes(OA\Schema::class) !== []) {
                $classes[] = $class;
            }
        }

        return $classes;
    }

    /**
     * @return ReflectionClass<object>|null
     */
    private function classDeclaredIn(string $path): ?ReflectionClass
    {
        $source = (string)file_get_contents($path);
        if (
            preg_match('/^namespace (.+);$/m', $source, $namespace) !== 1
            || preg_match('/^(?:final |readonly |abstract )*(?:class|enum) (\w+)/m', $source, $name) !== 1
        ) {
            return null;
        }

        $className = $namespace[1] . '\\' . $name[1];
        if (class_exists($className) === false && enum_exists($className) === false) {
            return null;
        }

        return new ReflectionClass($className);
    }
}
