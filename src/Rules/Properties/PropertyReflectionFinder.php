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
		#[AutowiredParameter(ref: '%featureToggles.checkStaticAccessThroughStrings%')]
		private bool $checkStaticAccessThroughStrings,
	)
	{
	}

	/**
	 * A property of a union of objects is found once per member (see splitPropertyHolder()).
	 * Pass $splitUnionHolder false for a value computed from the whole union's property, such
	 * as the array a dim write puts back: it is the union of the values each member gets, so
	 * it is found once, writable with any type one of the members takes.
	 *
	 * A static property accessed through a string, such as `$class::$count`, is found
	 * on the class the string names.
	 *
	 * @param Node\Expr\PropertyFetch|Node\Expr\StaticPropertyFetch $propertyFetch
	 * @return FoundPropertyReflection[]
	 */
	public function findPropertyReflectionsFromNode($propertyFetch, Scope $scope, bool $splitUnionHolder = true): array
	{
		if ($propertyFetch instanceof Node\Expr\PropertyFetch) {
			$isStatic = false;
			$holder = $propertyFetch->var;
			if ($propertyFetch->name instanceof Node\Identifier) {
				$names = [$propertyFetch->name->name];
			} else {
				$names = array_map(static fn (ConstantStringType $name): string => $name->getValue(), $scope->getType($propertyFetch->name)->getConstantStrings());
			}
		} else {
			$isStatic = true;
			$holder = $propertyFetch->class;
			if ($propertyFetch->name instanceof VarLikeIdentifier) {
				$names = [$propertyFetch->name->name];
			} else {
				$names = array_map(static fn (ConstantStringType $name): string => $name->getValue(), $scope->getType($propertyFetch->name)->getConstantStrings());
			}
		}

		$reflections = [];
		if (!$this->checkUnionReceiverMembers) {
			$propertyHolderType = $holder instanceof Node\Name ? $scope->resolveTypeByName($holder) : $scope->getType($holder);
			foreach ($names as $name) {
				$reflection = $this->findPropertyReflection(
					$this->resolveClassString($propertyHolderType, $isStatic),
					$name,
					$isStatic,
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
			$holderType = $holder instanceof Node\Name ? $nameScope->resolveTypeByName($holder) : $nameScope->getType($holder);
			$memberReflections = [];
			foreach ($this->splitPropertyHolder($holder, $holderType, $name, $isStatic) as [$propertyHolderType, $holderCondition]) {
				$reflection = $this->findPropertyReflection($this->resolveClassString($propertyHolderType, $isStatic), $name, $isStatic, $nameScope, $holderCondition);
				if ($reflection === null) {
					continue;
				}

				$memberReflections[] = $reflection;
			}

			if (!$splitUnionHolder && count($memberReflections) > 1) {
				$unionHolderType = $this->resolveClassString($holderType, $isStatic);
				$unionProperty = $isStatic ? $unionHolderType->getStaticProperty($name, $nameScope) : $unionHolderType->getInstanceProperty($name, $nameScope);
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

	/**
	 * A property of a union of objects is found once per member, with the scope narrowed
	 * to it, like a dynamic name is found once per name: a value that varies together
	 * with the object, such as one assigned in the same branches, is then read as what
	 * it is for that member. The scope is narrowed only when a caller asks for it.
	 * A union of class-strings is split into its strings, so the scope is narrowed to
	 * the string the value was read through.
	 *
	 * @return list<array{Type, Expr|null}>
	 */
	private function splitPropertyHolder(Expr|Node\Name $holder, Type $holderType, string $propertyName, bool $isStatic): array
	{
		if (
			$holder instanceof Node\Name
			|| !$holderType instanceof UnionType
			|| $holderType instanceof BenevolentUnionType
			|| $holderType instanceof TemplateType
			|| !($isStatic ? $this->resolveClassString($holderType, $isStatic)->hasStaticProperty($propertyName) : $holderType->hasInstanceProperty($propertyName))->yes()
		) {
			return [[$holderType, null]];
		}

		return array_map(
			static fn (Type $memberType): array => [$memberType, new Expr\BinaryOp\Identical($holder, new TypeExpr($memberType))],
			$holderType->getTypes(),
		);
	}

	private function resolveClassString(Type $propertyHolderType, bool $isStatic): Type
	{
		if (!$isStatic || !$this->checkStaticAccessThroughStrings || $propertyHolderType->isString()->no()) {
			return $propertyHolderType;
		}

		return $propertyHolderType->getObjectTypeOrClassStringObjectType();
	}

	/**
	 * Variant of findPropertyReflectionFromNode() for callers that already hold
	 * the property holder's type (e.g. from an ExpressionResult) - the receiver
	 * is not re-read through Scope::getType().
	 * Like findPropertyReflectionsFromNode(), it finds a static property accessed
	 * through a string on the class the string names.
	 *
	 * @param Node\Expr\PropertyFetch|Node\Expr\StaticPropertyFetch $propertyFetch
	 */
	public function findPropertyReflectionFromNodeWithHolderType($propertyFetch, Type $propertyHolderType, Scope $scope): ?FoundPropertyReflection
	{
		if ($propertyFetch instanceof Node\Expr\PropertyFetch) {
			if ($propertyFetch->name instanceof Node\Identifier) {
				return $this->findPropertyReflection($propertyHolderType, $propertyFetch->name->name, false, $scope);
			}

			$nameType = $scope->getType($propertyFetch->name);
			$nameTypeConstantStrings = $nameType->getConstantStrings();
			if (count($nameTypeConstantStrings) === 1) {
				return $this->findPropertyReflection($propertyHolderType, $nameTypeConstantStrings[0]->getValue(), false, $scope);
			}

			return null;
		}

		if (!$propertyFetch->name instanceof Node\Identifier) {
			return null;
		}

		return $this->findPropertyReflection($this->resolveClassString($propertyHolderType, true), $propertyFetch->name->name, true, $scope);
	}

	/**
	 * @param Node\Expr\PropertyFetch|Node\Expr\StaticPropertyFetch $propertyFetch
	 */
	public function findPropertyReflectionFromNode($propertyFetch, Scope $scope): ?FoundPropertyReflection
	{
		if ($propertyFetch instanceof Node\Expr\PropertyFetch) {
			$propertyHolderType = $scope->getType($propertyFetch->var);
			if ($propertyFetch->name instanceof Node\Identifier) {
				return $this->findPropertyReflection($propertyHolderType, $propertyFetch->name->name, false, $scope);
			}

			$nameType = $scope->getType($propertyFetch->name);
			$nameTypeConstantStrings = $nameType->getConstantStrings();
			if (count($nameTypeConstantStrings) === 1) {
				return $this->findPropertyReflection($propertyHolderType, $nameTypeConstantStrings[0]->getValue(), false, $scope);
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

		return $this->findPropertyReflection($propertyHolderType, $propertyFetch->name->name, true, $scope);
	}

	private function findPropertyReflection(Type $propertyHolderType, string $propertyName, bool $isStatic, Scope $scope, ?Expr $scopeCondition = null): ?FoundPropertyReflection
	{
		if ($isStatic) {
			if (!$propertyHolderType->hasStaticProperty($propertyName)->yes()) {
				return null;
			}

			$originalProperty = $propertyHolderType->getStaticProperty($propertyName, $scope);
		} else {
			if (!$propertyHolderType->hasInstanceProperty($propertyName)->yes()) {
				return null;
			}

			$originalProperty = $propertyHolderType->getInstanceProperty($propertyName, $scope);
		}

		return new FoundPropertyReflection(
			$originalProperty,
			$scope,
			$propertyName,
			$originalProperty->getReadableType(),
			$originalProperty->getWritableType(),
			$scopeCondition,
		);
	}

}
