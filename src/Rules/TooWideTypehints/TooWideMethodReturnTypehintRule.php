<?php declare(strict_types = 1);

namespace PHPStan\Rules\TooWideTypehints;

use PhpParser\Node;
use PHPStan\Analyser\CollectedDataEmitter;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Node\MethodReturnStatementsNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use function in_array;
use function sprintf;

/**
 * @phpstan-import-type MemberError from TooWideTypeCheck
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
		$isClosedProject = $this->overridableMemberHelper->isClosedProject();
		$isFixEnabled = $this->check->isReturnTypeFixEnabled();
		// the fix of an overridden method keeps what the overriding methods return and declare
		if ($isClosedProject || ($isFixEnabled && $this->checkProtectedAndPublicMethods)) {
			$classReflection = $node->getClassReflection();
			foreach ($this->overridableMemberHelper->findOverriddenMethods($classReflection, $method->getName()) as $overriddenMethod) {
				$usedMembers = $this->check->getUsedOverriddenReturnTypeMembers($node, $overriddenMethod->getOnlyVariant(), $scope);
				if ($usedMembers === null) {
					continue;
				}

				$declaredMembers = $isFixEnabled
					? $this->check->getDeclaredOverriddenReturnTypeMembers($overriddenMethod->getOnlyVariant(), $method, TooWideReturnTypeFixer::hasOwnReturnTag($node->getClassMethod()), $scope)
					: null;

				$this->overridableMemberHelper->emitUsage(
					$scope,
					OverridableMemberHelper::KIND_RETURN,
					$overriddenMethod->getDeclaringClass()->getName(),
					OverridableMemberHelper::getMethodKey($overriddenMethod->getName()),
					0,
					$usedMembers,
					$declaredMembers,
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
						false,
					);
					if ($result !== null) {
						$this->emitDeclaration($node, $scope, $result, false);
					}

					return [];
				}

				if (!$this->checkProtectedAndPublicMethods) {
					return [];
				}

				if ($isFirstDeclaration) {
					return [];
				}

				$errors = $this->check->checkFunctionReturnType(
					$node,
					$method->getNativeReturnType(),
					$method->getPhpDocReturnType(),
					$functionDescription,
					$checkDescendantClass,
					$scope,
				);
				if (!$isFixEnabled || !self::hasRemovableMemberErrors($errors)) {
					return $errors;
				}

				// the same errors, reported with a fix that keeps what the analysed overriding methods need
				$result = $this->check->createOverridableReturnTypeErrors($node, $method, $functionDescription, $checkDescendantClass, $scope, false);
				if ($result === null) {
					return $errors;
				}

				$this->emitDeclaration($node, $scope, $result, true);

				return [];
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

	/**
	 * @param array{list<int>, list<MemberError>} $result
	 */
	private function emitDeclaration(MethodReturnStatementsNode $node, Scope&CollectedDataEmitter $scope, array $result, bool $ownOnly): void
	{
		$method = $node->getMethodReflection();
		$classMethod = $node->getClassMethod();
		$plan = $this->check->createReturnTypeFixPlan($node, $method->getNativeReturnType(), $method->getPhpDocReturnType(), true, $scope);
		$this->overridableMemberHelper->emitReturnTypeDeclaration(
			$scope,
			$node->getClassReflection()->getName(),
			OverridableMemberHelper::getMethodKey($method->getName()),
			$node->getStartLine(),
			$result[0],
			$result[1],
			$ownOnly,
			$plan !== null ? [
				'plan' => $plan,
				'nativeUsed' => $this->check->getNativelyUsedReturnTypeMembers($node, $method, $result[0], $scope),
				'startPos' => $classMethod->getStartFilePos(),
				'endPos' => $classMethod->getEndFilePos(),
			] : null,
		);
	}

	/**
	 * @param list<IdentifierRuleError> $errors
	 */
	private static function hasRemovableMemberErrors(array $errors): bool
	{
		foreach ($errors as $error) {
			if (in_array($error->getIdentifier(), ['return.unusedType', 'return.tooWideBool'], true)) {
				return true;
			}
		}

		return false;
	}

}
