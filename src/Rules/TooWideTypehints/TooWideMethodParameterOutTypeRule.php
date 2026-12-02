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
final class TooWideMethodParameterOutTypeRule implements Rule
{

	public function __construct(
		private TooWideParameterOutTypeCheck $check,
		#[AutowiredParameter(ref: '%checkTooWideParameterOutInProtectedAndPublicMethods%')]
		private bool $checkProtectedAndPublicMethods,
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
		$inMethod = $node->getMethodReflection();
		$parameters = $inMethod->getParameters();
		$isClosedProject = $this->overridableMemberHelper->isClosedProject();
		if ($isClosedProject) {
			foreach ($this->overridableMemberHelper->findOverriddenMethods($node->getClassReflection(), $inMethod->getName()) as $overriddenMethod) {
				$usedMembersByParameter = $this->check->getUsedOverriddenMembers(
					$node->getExecutionEnds(),
					$node->getReturnStatements(),
					$parameters,
					$overriddenMethod->getOnlyVariant()->getParameters(),
					$scope,
				);
				foreach ($usedMembersByParameter as $slot => $usedMembers) {
					$this->overridableMemberHelper->emitUsage(
						$scope,
						OverridableMemberHelper::KIND_PARAMETER_OUT,
						$overriddenMethod->getDeclaringClass()->getName(),
						OverridableMemberHelper::getMethodKey($overriddenMethod->getName()),
						$slot,
						$usedMembers,
					);
				}
			}
		}

		$functionDescription = sprintf('Method %s::%s()', $inMethod->getDeclaringClass()->getDisplayName(), $inMethod->getName());
		if (!$inMethod->isPrivate()) {
			if (!$inMethod->getDeclaringClass()->isFinal() && !$inMethod->isFinal()->yes()) {
				if ($isClosedProject) {
					foreach ($this->check->createOverridableErrors(
						$node->getExecutionEnds(),
						$node->getReturnStatements(),
						$parameters,
						$functionDescription,
					) as $slot => [$usedMembers, $memberErrors]) {
						$this->overridableMemberHelper->emitDeclaration(
							$scope,
							OverridableMemberHelper::KIND_PARAMETER_OUT,
							$node->getClassReflection()->getName(),
							OverridableMemberHelper::getMethodKey($inMethod->getName()),
							$slot,
							$node->getStartLine(),
							$usedMembers,
							$memberErrors,
						);
					}

					return [];
				}

				if (!$this->checkProtectedAndPublicMethods) {
					return [];
				}
			}
		}

		return $this->check->check(
			$node->getStartLine(),
			$node->getExecutionEnds(),
			$node->getReturnStatements(),
			$inMethod->getParameters(),
			$functionDescription,
		);
	}

}
