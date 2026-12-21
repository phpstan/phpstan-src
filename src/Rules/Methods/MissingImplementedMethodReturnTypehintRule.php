<?php declare(strict_types = 1);

namespace PHPStan\Rules\Methods;

use PhpParser\Node;
use PHPStan\Analyser\CollectedDataEmitter;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\DependencyInjection\ValidatesStubFiles;
use PHPStan\Node\MethodReturnStatementsNode;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\MissingReturnTypeCollector;
use PHPStan\Rules\MissingReturnTypeFixer;
use PHPStan\Rules\MissingTypehintCheck;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Rules\TooWideTypehints\OverridableMemberHelper;
use PHPStan\Type\MixedType;
use function array_map;
use function sprintf;
use function strtolower;

/**
 * Reports the missing return type and the missing iterable value type of methods with a body,
 * where the returned types are known. MissingMethodReturnTypehintRule reports them for methods without a body.
 *
 * With the fixMissingReturnTypes feature toggle, the errors are fixed with the returned type. The return type
 * of a method that can be overridden in a closed project depends on the overriding methods,
 * MissingReturnTypeFixRule reports and fixes it.
 *
 * @implements Rule<MethodReturnStatementsNode>
 */
#[RegisteredRule(level: 6)]
#[ValidatesStubFiles]
final class MissingImplementedMethodReturnTypehintRule implements Rule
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
		return MethodReturnStatementsNode::class;
	}

	public function processNode(Node $node, Scope&CollectedDataEmitter $scope): array
	{
		if (
			$scope->isInTrait()
			&& $node->getClassMethod()->getAttribute('originalTraitMethodName') === '__construct'
		) {
			return [];
		}

		$methodReflection = $node->getMethodReflection();
		$returnType = $methodReflection->getReturnType();

		$errors = [];
		if ($returnType instanceof MixedType && !$returnType->isExplicitMixed()) {
			$errors[] = [
				sprintf(
					'Method %s::%s() has no return type specified.',
					$methodReflection->getDeclaringClass()->getDisplayName(),
					$methodReflection->getName(),
				),
				'missingType.return',
				null,
			];
		} else {
			foreach ($this->missingTypehintCheck->getIterableTypesWithMissingValueTypehint($returnType) as $iterableTypeDescription) {
				$errors[] = [
					sprintf(
						'Method %s::%s() return type has no value type specified in %s.',
						$methodReflection->getDeclaringClass()->getDisplayName(),
						$methodReflection->getName(),
						$iterableTypeDescription,
					),
					'missingType.iterableValue',
					MissingTypehintCheck::MISSING_ITERABLE_VALUE_TYPE_TIP,
				];
			}
		}

		if (!$this->fixer->isEnabled()) {
			return array_map(static fn (array $error) => self::buildError($error)->build(), $errors);
		}

		return $this->processFixableErrors($node, $scope, $errors);
	}

	/**
	 * @param list<array{string, 'missingType.return'|'missingType.iterableValue', string|null}> $errors
	 * @return list<IdentifierRuleError>
	 */
	private function processFixableErrors(MethodReturnStatementsNode $node, Scope&CollectedDataEmitter $scope, array $errors): array
	{
		$classReflection = $node->getClassReflection();
		$methodReflection = $node->getMethodReflection();
		$classMethod = $node->getClassMethod();
		$isClosedProject = $this->overridableMemberHelper->isClosedProject();
		$isOverridable = !$methodReflection->isPrivate()
			&& !$classReflection->isFinal()
			&& !$methodReflection->isFinal()->yes()
			&& strtolower($methodReflection->getName()) !== '__construct';
		$isInTrait = $scope->isInTrait();

		$overrides = [];
		if ($isClosedProject) {
			foreach ($this->overridableMemberHelper->findOverriddenMethods($classReflection, $methodReflection->getName()) as $overriddenMethod) {
				$overrides[] = MissingReturnTypeFixer::getKey($overriddenMethod->getDeclaringClass()->getName(), $overriddenMethod->getName());
			}
		}

		// what the method returns fixes only its own errors and the methods it overrides
		if ($errors === [] && $overrides === []) {
			return [];
		}

		$returnInfo = $this->fixer->getReturnInfo($node);
		[$parentReturnType, $parentNativeReturnType] = $this->fixer->findParentReturnTypes($classReflection, $methodReflection->getName());
		// the methods overriding a method in an open project are not known, it is not fixed,
		// and a method of a trait is fixed with what it returns in all the classes using the trait
		$isDeferred = $errors !== [] && ($isInTrait || ($isOverridable && $isClosedProject));

		$ruleErrors = [];
		$fixedNatively = false;
		if (!$isDeferred) {
			$fix = null;
			if (!$isInTrait && !$isOverridable) {
				$type = $this->fixer->combine([$returnInfo]);
				if ($type !== null) {
					$fix = $this->fixer->createFix($classMethod->returnType !== null ? $methodReflection->getNativeReturnType() : null, $type, $type, $classReflection, $parentReturnType, $parentNativeReturnType);
				}
			}

			$fixedNatively = $fix !== null && $classMethod->returnType === null;
			foreach ($errors as $error) {
				$builder = self::buildError($error);
				if ($fix !== null) {
					$builder->fixNode($classMethod, $fix);
				}
				$ruleErrors[] = $builder->build();
			}
		}

		if ($isDeferred || $overrides !== []) {
			$traitMethod = null;
			$className = $classReflection->getName();
			$file = $scope->getFile();
			if ($isInTrait) {
				// the types are resolved in the trait, $this of each class using it is static there
				$traitReflection = $scope->getTraitReflection();
				$className = $traitReflection->getName();
				$traitMethod = MissingReturnTypeFixer::getKey($className, $classMethod->getAttribute('originalTraitMethodName') ?? $classMethod->name->toString());
				$file = $traitReflection->getFileName() ?? $file;
			}

			$scope->emitCollectedData(MissingReturnTypeCollector::class, [
				'key' => MissingReturnTypeFixer::getKey($classReflection->getName(), $methodReflection->getName()),
				'traitMethod' => $traitMethod,
				'class' => $className,
				'overrides' => $overrides,
				'overridable' => $isOverridable,
				'returnInfo' => $this->fixer->serializeReturnInfo($returnInfo),
				'parentReturnType' => $parentReturnType !== null ? $this->fixer->serialize($parentReturnType) ?? false : null,
				'parentNativeReturnType' => $parentNativeReturnType !== null ? $this->fixer->serialize($parentNativeReturnType) ?? false : null,
				'nativeReturnType' => $classMethod->returnType !== null ? $this->fixer->serialize($methodReflection->getNativeReturnType()) ?? false : null,
				'fixedNatively' => $fixedNatively,
				'errors' => $isDeferred ? $errors : [],
				'file' => $file,
				'fileDescription' => $scope->getFileDescription(),
				'line' => $node->getStartLine(),
				'startPos' => $classMethod->getStartFilePos(),
				'endPos' => $classMethod->getEndFilePos(),
			]);
		}

		return $ruleErrors;
	}

	/**
	 * @param array{string, 'missingType.return'|'missingType.iterableValue', string|null} $error
	 * @return RuleErrorBuilder<IdentifierRuleError>
	 */
	private static function buildError(array $error): RuleErrorBuilder
	{
		$builder = RuleErrorBuilder::message($error[0])->identifier($error[1]);
		if ($error[2] !== null) {
			$builder->tip($error[2]);
		}

		return $builder;
	}

}
