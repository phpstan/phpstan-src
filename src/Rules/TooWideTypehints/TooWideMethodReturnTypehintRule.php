<?php declare(strict_types = 1);

namespace PHPStan\Rules\TooWideTypehints;

use PhpParser\Node;
use PHPStan\Analyser\CollectedDataEmitter;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Node\MethodReturnStatementsNode;
use PHPStan\Rules\Rule;
use function sprintf;

/**
 * @implements Rule<MethodReturnStatementsNode>
 */
#[RegisteredRule(level: 4)]
final class TooWideMethodReturnTypehintRule implements Rule
{

	public function __construct(
		#[AutowiredParameter(ref: '%checkTooWideReturnTypesInProtectedAndPublicMethods%')]
		private bool $checkProtectedAndPublicMethods,
		private TooWideTypeCheck $check,
		private OverridableMemberHelper $overridableMemberHelper,
	)
	{
	}

	public function getNodeType(): string
	{
		return MethodReturnStatementsNode::class;
	}

	public function processNode(Node $node, Scope&CollectedDataEmitter $scope): array
	{
		$method = $node->getMethodReflection();
		$classReflection = $node->getClassReflection();
		$isClosedProject = $this->overridableMemberHelper->isClosedProject();
		if ($isClosedProject) {
			foreach ($this->overridableMemberHelper->findOverriddenMethods($classReflection, $method->getName()) as $overriddenMethod) {
				$usedMembers = $this->check->getUsedOverriddenReturnTypeMembers($node, $overriddenMethod->getOnlyVariant(), $scope);
				if ($usedMembers === null) {
					continue;
				}

				$this->overridableMemberHelper->emitUsage(
					$scope,
					OverridableMemberHelper::KIND_RETURN,
					$overriddenMethod->getDeclaringClass()->getName(),
					OverridableMemberHelper::getMethodKey($overriddenMethod->getName()),
					0,
					$usedMembers,
				);
			}
		}

		if ($scope->isInTrait()) {
			return [];
		}
		$isFirstDeclaration = $method->getPrototype()->getDeclaringClass() === $method->getDeclaringClass();
		$checkDescendantClass = !$isFirstDeclaration && !$method->isPrivate();
		$functionDescription = sprintf(
			'Method %s::%s()',
			$method->getDeclaringClass()->getDisplayName(),
			$method->getName(),
		);
		if (!$method->isPrivate()) {
			if (!$method->getDeclaringClass()->isFinal() && !$method->isFinal()->yes()) {
				if ($isClosedProject) {
					$result = $this->check->createOverridableReturnTypeErrors(
						$node,
						$method,
						$functionDescription,
						$checkDescendantClass,
						$scope,
					);
					if ($result !== null) {
						$this->overridableMemberHelper->emitDeclaration(
							$scope,
							OverridableMemberHelper::KIND_RETURN,
							$classReflection->getName(),
							OverridableMemberHelper::getMethodKey($method->getName()),
							0,
							$node->getStartLine(),
							$result[0],
							$result[1],
						);
					}

					return [];
				}

				if (!$this->checkProtectedAndPublicMethods) {
					return [];
				}

				if ($isFirstDeclaration) {
					return [];
				}
			}
		}

		return $this->check->checkFunctionReturnType(
			$node,
			$method->getNativeReturnType(),
			$method->getPhpDocReturnType(),
			$functionDescription,
			$checkDescendantClass,
			$scope,
		);
	}

}
