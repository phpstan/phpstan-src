<?php declare(strict_types = 1);

namespace PHPStan\Rules\Methods;

use PhpParser\Node;
use PHPStan\Analyser\CollectedDataEmitter;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\DependencyInjection\ValidatesStubFiles;
use PHPStan\Node\InClassMethodNode;
use PHPStan\Rules\MissingReturnTypeCollector;
use PHPStan\Rules\MissingReturnTypeFixer;
use PHPStan\Rules\MissingTypehintCheck;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Rules\TooWideTypehints\OverridableMemberHelper;
use PHPStan\Type\MixedType;
use PHPStan\Type\VerbosityLevel;
use function sprintf;

/**
 * @implements Rule<InClassMethodNode>
 */
#[RegisteredRule(level: 6)]
#[ValidatesStubFiles]
final class MissingMethodReturnTypehintRule implements Rule
{

	public function __construct(
		private MissingTypehintCheck $missingTypehintCheck,
		private MissingReturnTypeFixer $fixer,
		private OverridableMemberHelper $overridableMemberHelper,
	)
	{
	}

	public function getNodeType(): string
	{
		return InClassMethodNode::class;
	}

	public function processNode(Node $node, Scope&CollectedDataEmitter $scope): array
	{
		$methodReflection = $node->getMethodReflection();
		if ($scope->isInTrait()) {
			$methodNode = $node->getOriginalNode();
			$originalMethodName = $methodNode->getAttribute('originalTraitMethodName');
			if ($originalMethodName === '__construct') {
				return [];
			}
		}
		$returnType = $methodReflection->getReturnType();

		// MissingImplementedMethodReturnTypehintRule reports these for methods with a body
		$hasBody = $node->getOriginalNode()->stmts !== null;
		if (!$hasBody) {
			$this->emitOverridingMethodWithoutBody($node, $scope);
		}
		if ($returnType instanceof MixedType && !$returnType->isExplicitMixed()) {
			if ($hasBody) {
				return [];
			}

			return [
				RuleErrorBuilder::message(sprintf(
					'Method %s::%s() has no return type specified.',
					$methodReflection->getDeclaringClass()->getDisplayName(),
					$methodReflection->getName(),
				))->identifier('missingType.return')->build(),
			];
		}

		$messages = [];
		if (!$hasBody) {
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
		}

		foreach ($this->missingTypehintCheck->getNonGenericObjectTypesWithGenericClass($returnType) as [$name, $genericTypeNames]) {
			$messages[] = RuleErrorBuilder::message(sprintf(
				'Method %s::%s() return type with generic %s does not specify its types: %s',
				$methodReflection->getDeclaringClass()->getDisplayName(),
				$methodReflection->getName(),
				$name,
				$genericTypeNames,
			))
				->identifier('missingType.generics')
				->build();
		}

		foreach ($this->missingTypehintCheck->getCallablesWithMissingSignature($returnType) as $callableType) {
			$messages[] = RuleErrorBuilder::message(sprintf(
				'Method %s::%s() return type has no signature specified for %s.',
				$methodReflection->getDeclaringClass()->getDisplayName(),
				$methodReflection->getName(),
				$callableType->describe(VerbosityLevel::typeOnly()),
			))->identifier('missingType.callable')->build();
		}

		return $messages;
	}

	/**
	 * An abstract method overriding a method with a body has to declare a native return type
	 * before MissingReturnTypeFixRule can declare one in the overridden method.
	 */
	private function emitOverridingMethodWithoutBody(InClassMethodNode $node, Scope&CollectedDataEmitter $scope): void
	{
		if (!$this->fixer->isEnabled() || !$this->overridableMemberHelper->isClosedProject()) {
			return;
		}

		$classReflection = $node->getClassReflection();
		$methodReflection = $node->getMethodReflection();
		$overrides = [];
		foreach ($this->overridableMemberHelper->findOverriddenMethods($classReflection, $methodReflection->getName()) as $overriddenMethod) {
			$overrides[] = MissingReturnTypeFixer::getKey($overriddenMethod->getDeclaringClass()->getName(), $overriddenMethod->getName());
		}

		if ($overrides === []) {
			return;
		}

		$classMethod = $node->getOriginalNode();
		$scope->emitCollectedData(MissingReturnTypeCollector::class, [
			'key' => MissingReturnTypeFixer::getKey($classReflection->getName(), $methodReflection->getName()),
			'traitMethod' => null,
			'class' => $classReflection->getName(),
			'overrides' => $overrides,
			'overridable' => true,
			'returnInfo' => null,
			'parentReturnType' => null,
			'parentNativeReturnType' => null,
			'nativeReturnType' => $classMethod->returnType !== null ? $this->fixer->serialize($methodReflection->getNativeReturnType()) ?? false : null,
			'fixedNatively' => false,
			'errors' => [],
			'file' => $scope->getFile(),
			'fileDescription' => $scope->getFileDescription(),
			'line' => $node->getStartLine(),
			'startPos' => $classMethod->getStartFilePos(),
			'endPos' => $classMethod->getEndFilePos(),
		]);
	}

}
