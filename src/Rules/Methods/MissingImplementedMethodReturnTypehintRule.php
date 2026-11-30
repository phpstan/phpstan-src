<?php declare(strict_types = 1);

namespace PHPStan\Rules\Methods;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\DependencyInjection\ValidatesStubFiles;
use PHPStan\Node\MethodReturnStatementsNode;
use PHPStan\Rules\MissingTypehintCheck;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\MixedType;
use function sprintf;

/**
 * Reports the missing return type and the missing iterable value type of methods with a body,
 * where the returned types are known. MissingMethodReturnTypehintRule reports them for methods without a body.
 *
 * @implements Rule<MethodReturnStatementsNode>
 */
#[RegisteredRule(level: 6)]
#[ValidatesStubFiles]
final class MissingImplementedMethodReturnTypehintRule implements Rule
{

	public function __construct(private MissingTypehintCheck $missingTypehintCheck)
	{
	}

	public function getNodeType(): string
	{
		return MethodReturnStatementsNode::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		if (
			$scope->isInTrait()
			&& $node->getClassMethod()->getAttribute('originalTraitMethodName') === '__construct'
		) {
			return [];
		}

		$methodReflection = $node->getMethodReflection();
		$returnType = $methodReflection->getReturnType();

		if ($returnType instanceof MixedType && !$returnType->isExplicitMixed()) {
			return [
				RuleErrorBuilder::message(sprintf(
					'Method %s::%s() has no return type specified.',
					$methodReflection->getDeclaringClass()->getDisplayName(),
					$methodReflection->getName(),
				))->identifier('missingType.return')->build(),
			];
		}

		$messages = [];
		foreach ($this->missingTypehintCheck->getIterableTypesWithMissingValueTypehint($returnType) as $iterableTypeDescription) {
			$messages[] = RuleErrorBuilder::message(sprintf(
				'Method %s::%s() return type has no value type specified in %s.',
				$methodReflection->getDeclaringClass()->getDisplayName(),
				$methodReflection->getName(),
				$iterableTypeDescription,
			))
				->tip(MissingTypehintCheck::MISSING_ITERABLE_VALUE_TYPE_TIP)
				->identifier('missingType.iterableValue')
				->build();
		}

		return $messages;
	}

}
