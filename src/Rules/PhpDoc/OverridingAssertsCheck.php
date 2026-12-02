<?php declare(strict_types = 1);

namespace PHPStan\Rules\PhpDoc;

use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\PhpDoc\Tag\AssertTag;
use PHPStan\Reflection\Assertions;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\Generic\TemplateTypeHelper;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\MixedType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\VerbosityLevel;
use function array_key_exists;
use function array_merge;
use function sprintf;
use function substr;
use function ucfirst;

/**
 * Checks that the assert tags of an overriding method or property keep the
 * promises of the overridden one: in every situation the parent's tags
 * narrow an expression (after the call, when it returns true, when it
 * returns false), the child's tags have to narrow it at least as much.
 *
 * Conditional asserts (-if-true, -if-false) narrow in both branches - the
 * other branch gets the negated type - so a child can't change their type
 * in either direction unless it never returns the other value. Asserting
 * more than the parent, or about other expressions, is fine.
 */
#[AutowiredService]
final class OverridingAssertsCheck
{

	/**
	 * @param array<string, string> $parameterNameMapping parent parameter name => child parameter name, without $
	 * @param array<string, Type> $parameterTypes parent parameter name => its type, without $
	 * @param string $conditionSubject "it returns" or "it is"
	 * @param string $identifier such as "method.childAssertType"
	 * @return list<IdentifierRuleError>
	 */
	public function check(
		Assertions $asserts,
		Type $returnType,
		string $description,
		ClassReflection $classReflection,
		Assertions $parentAsserts,
		string $parentDescription,
		ClassReflection $parentDeclaringClass,
		array $parameterNameMapping,
		array $parameterTypes,
		string $conditionSubject,
		string $identifier,
	): array
	{
		if ($parentAsserts->getAll() === []) {
			return [];
		}

		$ancestor = $classReflection->getAncestorWithClassName($parentDeclaringClass->getName());
		if ($ancestor !== null) {
			$parentAsserts = $parentAsserts->mapTypes(static fn (Type $type): Type => TemplateTypeHelper::resolveTemplateTypes(
				$type,
				$ancestor->getActiveTemplateTypeMap(),
				$ancestor->getCallSiteVarianceMap(),
				TemplateTypeVariance::createInvariant(),
			));
		}

		$branches = [
			'' => [$parentAsserts->getAsserts(), $asserts->getAsserts()],
		];
		$returnBoolean = $returnType->toBoolean();
		if (!$returnBoolean->isFalse()->yes()) {
			$branches[sprintf(' when %s true', $conditionSubject)] = [$parentAsserts->getAssertsIfTrue(), array_merge($asserts->getAsserts(), $asserts->getAssertsIfTrue())];
		}
		if (!$returnBoolean->isTrue()->yes()) {
			$branches[sprintf(' when %s false', $conditionSubject)] = [$parentAsserts->getAssertsIfFalse(), array_merge($asserts->getAsserts(), $asserts->getAssertsIfFalse())];
		}

		$errors = [];
		foreach ($branches as $branchDescription => [$parentBranchAsserts, $branchAsserts]) {
			$parentTypes = [];
			foreach ($parentBranchAsserts as $assert) {
				$parameterName = substr($assert->getParameter()->getParameterName(), 1);
				if (!array_key_exists($parameterName, $parameterNameMapping)) {
					continue;
				}

				$subject = $assert->getParameter()->changeParameterName('$' . $parameterNameMapping[$parameterName])->describe();
				$parentTypes[$subject] = $this->narrow($parentTypes[$subject] ?? $this->getStartType($subject, $parameterNameMapping, $parameterTypes), $assert);
			}

			foreach ($parentTypes as $subject => $parentType) {
				$type = null;
				foreach ($branchAsserts as $assert) {
					if ($assert->getParameter()->describe() !== $subject) {
						continue;
					}

					$type = $this->narrow($type ?? $this->getStartType($subject, $parameterNameMapping, $parameterTypes), $assert);
				}

				if ($type !== null && $parentType->isSuperTypeOf($type)->yes()) {
					continue;
				}

				if ($type === null) {
					$errors[] = RuleErrorBuilder::message(sprintf(
						'%s does not narrow %s%s, but overridden %s narrows it to %s.',
						ucfirst($description),
						$subject,
						$branchDescription,
						$parentDescription,
						$parentType->describe(VerbosityLevel::precise()),
					))
						->identifier($identifier)
						->tip('PHPDoc tags @phpstan-assert* are inherited only when the overriding declaration has none of its own.')
						->build();
					continue;
				}

				$errors[] = RuleErrorBuilder::message(sprintf(
					'%s narrows %s to %s%s, but overridden %s narrows it to %s.',
					ucfirst($description),
					$subject,
					$type->describe(VerbosityLevel::precise()),
					$branchDescription,
					$parentDescription,
					$parentType->describe(VerbosityLevel::precise()),
				))->identifier($identifier)->build();
			}
		}

		return $errors;
	}

	/**
	 * @param array<string, string> $parameterNameMapping
	 * @param array<string, Type> $parameterTypes
	 */
	private function getStartType(string $subject, array $parameterNameMapping, array $parameterTypes): Type
	{
		foreach ($parameterNameMapping as $parentParameterName => $parameterName) {
			if ($subject !== '$' . $parameterName || !array_key_exists($parentParameterName, $parameterTypes)) {
				continue;
			}

			return TemplateTypeHelper::resolveToBounds($parameterTypes[$parentParameterName]);
		}

		return new MixedType();
	}

	private function narrow(Type $type, AssertTag $assert): Type
	{
		$assertedType = TemplateTypeHelper::resolveToBounds($assert->getType());
		if ($assert->isNegated()) {
			return TypeCombinator::remove($type, $assertedType);
		}

		return TypeCombinator::intersect($type, $assertedType);
	}

}
