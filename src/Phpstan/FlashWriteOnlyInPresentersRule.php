<?php

declare(strict_types=1);

namespace kissj\Phpstan;

use kissj\AbstractController;
use kissj\FlashMessages\FlashMessagesBySession;
use kissj\Middleware\FailedEmailWarningMiddleware;
use kissj\Middleware\WebRefusalMiddleware;
use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use PHPStan\Type\TypeCombinator;

/**
 * @implements Rule<MethodCall>
 */
class FlashWriteOnlyInPresentersRule implements Rule
{
    private const array WRITING_METHODS = ['info', 'success', 'warning', 'error', 'add'];

    private const array ALLOWED_CLASSES = [
        AbstractController::class,
        WebRefusalMiddleware::class,
        FailedEmailWarningMiddleware::class,
        FlashMessagesBySession::class,
    ];

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (
            $node->name instanceof Identifier === false
            || in_array($node->name->name, self::WRITING_METHODS, true) === false
        ) {
            return [];
        }

        $namespace = $scope->getNamespace() ?? '';
        if ($namespace === 'Tests' || str_starts_with($namespace, 'Tests\\')) {
            return [];
        }

        $classReflection = $scope->getClassReflection();
        if ($classReflection !== null) {
            foreach (self::ALLOWED_CLASSES as $allowedClass) {
                if ($classReflection->getAncestorWithClassName($allowedClass) !== null) {
                    return [];
                }
            }
        }

        $targetType = TypeCombinator::removeNull($scope->getType($node->var));
        if ((new ObjectType(FlashMessagesBySession::class))->isSuperTypeOf($targetType)->yes() === false) {
            return [];
        }

        return [
            RuleErrorBuilder::message(
                'Write flash messages only in a controller or a presenter. A service returns a result or throws a '
                    . 'refusal.',
            )->identifier('kissj.flashWrite')->build(),
        ];
    }
}
