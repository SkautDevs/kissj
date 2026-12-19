<?php

declare(strict_types=1);

namespace kissj\Phpstan;

use kissj\Application\ApplicationGetter;
use kissj\Application\Middleware;
use kissj\Settings\EnvSettings;
use PhpParser\Node;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * @implements Rule<StaticCall>
 */
class EnvSettingsFromContainerOnlyAtBootRule implements Rule
{
    private const array ALLOWED_CLASSES = [ApplicationGetter::class, Middleware::class];

    public function getNodeType(): string
    {
        return StaticCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (
            $node->class instanceof Name === false
            || $node->name instanceof Identifier === false
            || $node->name->toLowerString() !== 'fromcontainer'
            || $scope->resolveName($node->class) !== EnvSettings::class
        ) {
            return [];
        }

        $namespace = $scope->getNamespace() ?? '';
        if ($namespace === 'Tests' || str_starts_with($namespace, 'Tests\\')) {
            return [];
        }

        if (in_array($scope->getClassReflection()?->getName(), self::ALLOWED_CLASSES, true)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(
                'Inject EnvSettings through the constructor. EnvSettings::fromContainer() is a service locator for '
                    . 'the app boot only (ApplicationGetter, Middleware).',
            )->identifier('kissj.envSettingsFromContainer')->build(),
        ];
    }
}
