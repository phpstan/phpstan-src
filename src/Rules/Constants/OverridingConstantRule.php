<?php declare(strict_types = 1);

namespace PHPStan\Rules\Constants;

use PhpParser\Node;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\RegisteredRule;
use PHPStan\Reflection\ClassConstantReflection;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\ShouldNotHappenException;
use PHPStan\Type\VerbosityLevel;
use function array_merge;
use function sprintf;

/**
 * @implements Rule<Node\Stmt\ClassConst>
 */
#[RegisteredRule(level: 0)]
final class OverridingConstantRule implements Rule
{

	public function __construct(
		#[AutowiredParameter]
		private bool $checkPhpDocMethodSignatures,
		private OverrideAttributeOnClassConstantCheck $overrideAttributeCheck,
	)
	{
	}

	public function getNodeType(): string
	{
		return Node\Stmt\ClassConst::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		if (!$scope->isInClass()) {
			throw new ShouldNotHappenException();
		}

		$errors = [];
		foreach ($node->consts as $const) {
			$constantName = $const->name->toString();
			$prototype = $this->overrideAttributeCheck->findPrototype($scope->getClassReflection(), $constantName);
			$errors = array_merge(
				$errors,
				$this->overrideAttributeCheck->check($scope, $node, $constantName, $prototype),
				$this->processSingleConstant($scope->getClassReflection(), $constantName),
			);
		}

		return $errors;
	}

	/**
	 * @return list<IdentifierRuleError>
	 */
	private function processSingleConstant(ClassReflection $classReflection, string $constantName): array
	{
		$errors = [];
		foreach ($this->findPrototypes($classReflection, $constantName) as $prototype) {
			$errors = array_merge($errors, $this->processPrototype($classReflection, $classReflection->getConstant($constantName), $prototype));
		}

		return $errors;
	}

	/**
	 * @return list<IdentifierRuleError>
	 */
	private function processPrototype(ClassReflection $classReflection, ClassConstantReflection $constantReflection, ClassConstantReflection $prototype): array
	{
		$errors = [];
		if ($prototype->isFinal()) {
			$errors[] = RuleErrorBuilder::message(sprintf(
				'Constant %s::%s overrides final constant %s::%s.',
				$classReflection->getDisplayName(false),
				$constantReflection->getName(),
				$prototype->getDeclaringClass()->getDisplayName(false),
				$prototype->getName(),
			))->identifier('classConstant.final')->nonIgnorable()->build();
		}

		if ($prototype->isPublic()) {
			if (!$constantReflection->isPublic()) {
				$errors[] = RuleErrorBuilder::message(sprintf(
					'%s constant %s::%s overriding public constant %s::%s should also be public.',
					$constantReflection->isPrivate() ? 'Private' : 'Protected',
					$constantReflection->getDeclaringClass()->getDisplayName(false),
					$constantReflection->getName(),
					$prototype->getDeclaringClass()->getDisplayName(false),
					$prototype->getName(),
				))->identifier('classConstant.visibility')->nonIgnorable()->build();
			}
		} elseif ($constantReflection->isPrivate()) {
			$errors[] = RuleErrorBuilder::message(sprintf(
				'Private constant %s::%s overriding protected constant %s::%s should be protected or public.',
				$constantReflection->getDeclaringClass()->getDisplayName(false),
				$constantReflection->getName(),
				$prototype->getDeclaringClass()->getDisplayName(false),
				$prototype->getName(),
			))->identifier('classConstant.visibility')->nonIgnorable()->build();
		}

		$prototypeNativeType = $prototype->getNativeType();
		if ($prototypeNativeType !== null) {
			$constantNativeType = $constantReflection->getNativeType();
			if ($constantNativeType !== null) {
				if (!$prototypeNativeType->isSuperTypeOf($constantNativeType)->yes()) {
					$errors[] = RuleErrorBuilder::message(sprintf(
						'Native type %s of constant %s::%s is not covariant with native type %s of constant %s::%s.',
						$constantNativeType->describe(VerbosityLevel::typeOnly()),
						$constantReflection->getDeclaringClass()->getDisplayName(false),
						$constantReflection->getName(),
						$prototypeNativeType->describe(VerbosityLevel::typeOnly()),
						$prototype->getDeclaringClass()->getDisplayName(false),
						$prototype->getName(),
					))->identifier('classConstant.nativeType')->nonIgnorable()->build();
				}
			} else {
				$errors[] = RuleErrorBuilder::message(sprintf(
					'Constant %s::%s overriding constant %s::%s (%s) should also have native type %s.',
					$constantReflection->getDeclaringClass()->getDisplayName(false),
					$constantReflection->getName(),
					$prototype->getDeclaringClass()->getDisplayName(false),
					$prototype->getName(),
					$prototypeNativeType->describe(VerbosityLevel::typeOnly()),
					$prototypeNativeType->describe(VerbosityLevel::typeOnly()),
				))->identifier('classConstant.missingNativeType')->nonIgnorable()->build();
			}
		}

		if (!$this->checkPhpDocMethodSignatures) {
			return $errors;
		}

		if (!$prototype->hasPhpDocType()) {
			return $errors;
		}

		if (!$constantReflection->hasPhpDocType()) {
			return $errors;
		}

		if (!$prototype->getValueType()->isSuperTypeOf($constantReflection->getValueType())->yes()) {
			$errors[] = RuleErrorBuilder::message(sprintf(
				'Type %s of constant %s::%s is not covariant with type %s of constant %s::%s.',
				$constantReflection->getValueType()->describe(VerbosityLevel::value()),
				$constantReflection->getDeclaringClass()->getDisplayName(false),
				$constantReflection->getName(),
				$prototype->getValueType()->describe(VerbosityLevel::value()),
				$prototype->getDeclaringClass()->getDisplayName(false),
				$prototype->getName(),
			))->identifier('classConstant.type')->build();
		}

		return $errors;
	}

	/**
	 * Every constant the declared constant has to be compatible with: the parent class constant,
	 * and the constants of interfaces the parent class does not already implement.
	 *
	 * @return list<ClassConstantReflection>
	 */
	private function findPrototypes(ClassReflection $classReflection, string $constantName): array
	{
		$prototypes = [];
		$parentClass = $classReflection->getParentClass();
		$parentInterfaces = $parentClass !== null ? $parentClass->getInterfaces() : [];
		foreach ($classReflection->getInterfaces() as $interfaceName => $interface) {
			if (isset($parentInterfaces[$interfaceName])) {
				continue;
			}
			if (!$interface->hasConstant($constantName)) {
				continue;
			}

			$constant = $interface->getConstant($constantName);
			if ($constant->getDeclaringClass()->getName() !== $interface->getName()) {
				// inherited from a parent interface which is checked separately
				continue;
			}

			$prototypes[] = $constant;
		}

		if ($parentClass === null || !$parentClass->hasConstant($constantName)) {
			return $prototypes;
		}

		$constant = $parentClass->getConstant($constantName);
		if (!$constant->isPrivate()) {
			$prototypes[] = $constant;
		}

		return $prototypes;
	}

}
