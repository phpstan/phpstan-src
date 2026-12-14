<?php declare(strict_types = 1);

namespace PHPStan\Rules\Properties;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\VarLikeIdentifier;
use PHPStan\Analyser\Scope;
use PHPStan\DependencyInjection\AutowiredParameter;
use PHPStan\DependencyInjection\AutowiredService;
use PHPStan\Node\Expr\TypeExpr;
use PHPStan\Type\BenevolentUnionType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\UnionType;
use function array_map;
use function array_merge;
use function count;

#[AutowiredService]
final class PropertyReflectionFinder
{

	public function __construct(
		#[AutowiredParameter(ref: '%featureToggles.checkUnionReceiverMembers%')]
		private bool $checkUnionReceiverMembers,
	)
	{
	}

	/**
	 * A property of a union of objects is found once per member (see splitPropertyHolder()).
	 * Pass $splitUnionHolder false for a value computed from the whole union's property, such
	 * as the array a dim write puts back: it is the union of the values each member gets, so
	 * it is found once, writable with any type one of the members takes.
	 *
	 * @param Node\Expr\PropertyFetch|Node\Expr\StaticPropertyFetch $propertyFetch
	 * @return FoundPropertyReflection[]
	 */
	public function findPropertyReflectionsFromNode($propertyFetch, Scope $scope, bool $splitUnionHolder = true): array
	{
		if ($propertyFetch instanceof Node\Expr\PropertyFetch) {
			if ($propertyFetch->name instanceof Node\Identifier) {
				$names = [$propertyFetch->name->name];
			} else {
				$names = array_map(static fn (ConstantStringType $name): string => $name->getValue(), $scope->getType($propertyFetch->name)->getConstantStrings());
			}

			$reflections = [];
			if (!$this->checkUnionReceiverMembers) {
				$propertyHolderType = $scope->getType($propertyFetch->var);
				foreach ($names as $name) {
					$reflection = $this->findInstancePropertyReflection(
						$propertyHolderType,
						$name,
						$propertyFetch->name instanceof Expr ? $scope->filterByTruthyValue(new Expr\BinaryOp\Identical(
							$propertyFetch->name,
							new String_($name),
						)) : $scope,
					);
					if ($reflection === null) {
						continue;
					}

					$reflections[] = $reflection;
				}

				return $reflections;
			}

			foreach ($names as $name) {
				$nameScope = $propertyFetch->name instanceof Expr ? $scope->filterByTruthyValue(new Expr\BinaryOp\Identical(
					$propertyFetch->name,
					new String_($name),
				)) : $scope;
				$memberReflections = [];
				foreach ($this->splitPropertyHolder($propertyFetch->var, $name, $nameScope) as [$propertyHolderType, $holderCondition]) {
					$reflection = $this->findInstancePropertyReflection($propertyHolderType, $name, $nameScope, $holderCondition);
					if ($reflection === null) {
						continue;
					}

					$memberReflections[] = $reflection;
				}

				if (!$splitUnionHolder && count($memberReflections) > 1) {
					$unionProperty = $nameScope->getType($propertyFetch->var)->getInstanceProperty($name, $nameScope);
					$memberReflections = [new FoundPropertyReflection(
						$unionProperty,
						$nameScope,
						$name,
						$unionProperty->getReadableType(),
						TypeCombinator::union(...array_map(static fn (FoundPropertyReflection $reflection): Type => $reflection->getWritableType(), $memberReflections)),
					)];
				}

				$reflections = array_merge($reflections, $memberReflections);
			}

			return $reflections;
		}

		if ($propertyFetch->class instanceof Node\Name) {
			$propertyHolderType = $scope->resolveTypeByName($propertyFetch->class);
		} else {
			$propertyHolderType = $scope->getType($propertyFetch->class);
		}

		if ($propertyFetch->name instanceof VarLikeIdentifier) {
			$names = [$propertyFetch->name->name];
		} else {
			$names = array_map(static fn (ConstantStringType $name): string => $name->getValue(), $scope->getType($propertyFetch->name)->getConstantStrings());
		}

		$reflections = [];
		foreach ($names as $name) {
			$reflection = $this->findStaticPropertyReflection(
				$propertyHolderType,
				$name,
				$propertyFetch->name instanceof Expr ? $scope->filterByTruthyValue(new Expr\BinaryOp\Identical(
					$propertyFetch->name,
					new String_($name),
				)) : $scope,
			);
			if ($reflection === null) {
				continue;
			}

			$reflections[] = $reflection;
		}

		return $reflections;
	}

	/**
	 * A property of a union of objects is found once per member, with the scope narrowed
	 * to it, like a dynamic name is found once per name: a value that varies together
	 * with the object, such as one assigned in the same branches, is then read as what
	 * it is for that member. The scope is narrowed only when a caller asks for it.
	 *
	 * @return list<array{Type, Expr|null}>
	 */
	private function splitPropertyHolder(Expr $holder, string $propertyName, Scope $scope): array
	{
		$holderType = $scope->getType($holder);
		if (
			!$holderType instanceof UnionType
			|| $holderType instanceof BenevolentUnionType
			|| $holderType instanceof TemplateType
			|| !$holderType->hasInstanceProperty($propertyName)->yes()
		) {
			return [[$holderType, null]];
		}

		return array_map(
			static fn (Type $memberType): array => [$memberType, new Expr\BinaryOp\Identical($holder, new TypeExpr($memberType))],
			$holderType->getTypes(),
		);
	}

	/**
	 * Variant of findPropertyReflectionFromNode() for callers that already hold
	 * the property holder's type (e.g. from an ExpressionResult) - the receiver
	 * is not re-read through Scope::getType().
	 *
	 * @param Node\Expr\PropertyFetch|Node\Expr\StaticPropertyFetch $propertyFetch
	 */
	public function findPropertyReflectionFromNodeWithHolderType($propertyFetch, Type $propertyHolderType, Scope $scope): ?FoundPropertyReflection
	{
		if ($propertyFetch instanceof Node\Expr\PropertyFetch) {
			if ($propertyFetch->name instanceof Node\Identifier) {
				return $this->findInstancePropertyReflection($propertyHolderType, $propertyFetch->name->name, $scope);
			}

			$nameType = $scope->getType($propertyFetch->name);
			$nameTypeConstantStrings = $nameType->getConstantStrings();
			if (count($nameTypeConstantStrings) === 1) {
				return $this->findInstancePropertyReflection($propertyHolderType, $nameTypeConstantStrings[0]->getValue(), $scope);
			}

			return null;
		}

		if (!$propertyFetch->name instanceof Node\Identifier) {
			return null;
		}

		return $this->findStaticPropertyReflection($propertyHolderType, $propertyFetch->name->name, $scope);
	}

	/**
	 * @param Node\Expr\PropertyFetch|Node\Expr\StaticPropertyFetch $propertyFetch
	 */
	public function findPropertyReflectionFromNode($propertyFetch, Scope $scope): ?FoundPropertyReflection
	{
		if ($propertyFetch instanceof Node\Expr\PropertyFetch) {
			$propertyHolderType = $scope->getType($propertyFetch->var);
			if ($propertyFetch->name instanceof Node\Identifier) {
				return $this->findInstancePropertyReflection($propertyHolderType, $propertyFetch->name->name, $scope);
			}

			$nameType = $scope->getType($propertyFetch->name);
			$nameTypeConstantStrings = $nameType->getConstantStrings();
			if (count($nameTypeConstantStrings) === 1) {
				return $this->findInstancePropertyReflection($propertyHolderType, $nameTypeConstantStrings[0]->getValue(), $scope);
			}

			return null;
		}

		if (!$propertyFetch->name instanceof Node\Identifier) {
			return null;
		}

		if ($propertyFetch->class instanceof Node\Name) {
			$propertyHolderType = $scope->resolveTypeByName($propertyFetch->class);
		} else {
			$propertyHolderType = $scope->getType($propertyFetch->class);
		}

		return $this->findStaticPropertyReflection($propertyHolderType, $propertyFetch->name->name, $scope);
	}

	private function findInstancePropertyReflection(Type $propertyHolderType, string $propertyName, Scope $scope, ?Expr $scopeCondition = null): ?FoundPropertyReflection
	{
		if (!$propertyHolderType->hasInstanceProperty($propertyName)->yes()) {
			return null;
		}

		$originalProperty = $propertyHolderType->getInstanceProperty($propertyName, $scope);

		return new FoundPropertyReflection(
			$originalProperty,
			$scope,
			$propertyName,
			$originalProperty->getReadableType(),
			$originalProperty->getWritableType(),
			$scopeCondition,
		);
	}

	private function findStaticPropertyReflection(Type $propertyHolderType, string $propertyName, Scope $scope): ?FoundPropertyReflection
	{
		if (!$propertyHolderType->hasStaticProperty($propertyName)->yes()) {
			return null;
		}

		$originalProperty = $propertyHolderType->getStaticProperty($propertyName, $scope);

		return new FoundPropertyReflection(
			$originalProperty,
			$scope,
			$propertyName,
			$originalProperty->getReadableType(),
			$originalProperty->getWritableType(),
		);
	}

}
