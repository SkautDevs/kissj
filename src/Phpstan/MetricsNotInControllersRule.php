<?php

declare(strict_types=1);

namespace kissj\Phpstan;

use kissj\AbstractController;
use kissj\Telemetry\Metrics;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * @implements Rule<MethodCall>
 */
class MetricsNotInControllersRule implements Rule
{
    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (
            $node->name instanceof Identifier === false
            || $node->name->name !== 'count'
        ) {
            return [];
        }

        $classReflection = $scope->getClassReflection();
        if (
            $classReflection === null
            || $classReflection->getAncestorWithClassName(AbstractController::class) === null
        ) {
            return [];
        }

        if ((new ObjectType(Metrics::class))->isSuperTypeOf($scope->getType($node->var))->yes() === false) {
            return [];
        }

        return [
            RuleErrorBuilder::message(
                'Count a metric in the service that makes the change. A controller only presents.',
            )->identifier('kissj.metricsInController')->build(),
        ];
    }
}
