<?php declare(strict_types = 1);

namespace PHPStan\Type\Generic;

use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Reflection\ClassReflection;
use PHPStan\ShouldNotHappenException;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\CompoundType;
use PHPStan\Type\IsSuperTypeOfResult;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\StaticType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeWithClassName;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_search;
use function count;

/** @api */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/GenericStaticType.cpp')]
class GenericStaticType extends StaticType
{

	private ?ObjectType $staticObjectType = null;

	private ?ClassReflection $resolvedClassReflection = null;

	/**
	 * @api
	 * @param array<int, Type> $types
	 * @param array<int, TemplateTypeVariance> $variances
	 */
	public function __construct(
		private ClassReflection $classReflection,
		private array $types,
		private ?Type $subtractedType,
		private array $variances,
	)
	{
		if (count($this->types) === 0) {
			throw new ShouldNotHappenException('Cannot create GenericStaticType with zero types.');
		}
		parent::__construct($classReflection, $subtractedType);
	}

	/**
	 * @return array<int, Type>
	 */
	public function getTypes(): array
	{
		return $this->types;
	}

	/** @return array<int, TemplateTypeVariance> */
	public function getVariances(): array
	{
		return $this->variances;
	}

	/** The class reflection with the type arguments of this type. */
	public function getClassReflection(): ClassReflection
	{
		return $this->resolvedClassReflection ??= $this->classReflection->withTypes($this->types)->withVariances($this->variances);
	}

	public function getStaticObjectType(): ObjectType
	{
		if ($this->staticObjectType === null) {
			if ($this->classReflection->isGeneric()) {
				return $this->staticObjectType = new GenericObjectType(
					$this->classReflection->getName(),
					$this->types,
					$this->subtractedType,
					$this->getClassReflection(),
					$this->variances,
				);
			}

			return $this->staticObjectType = parent::getStaticObjectType();
		}

		return $this->staticObjectType;
	}

	/**
	 * The ancestor keeps the type arguments the static object type has for
	 * that class - changeBaseClass() can only carry them down to a subclass.
	 */
	public function getAncestorWithClassName(string $className): ?TypeWithClassName
	{
		$ancestor = $this->getStaticObjectType()->getAncestorWithClassName($className);
		if ($ancestor === null) {
			return null;
		}

		$classReflection = $ancestor->getClassReflection();
		if ($classReflection === null) {
			return null;
		}

		if ($classReflection->getName() === $this->getClassName() || !$classReflection->isGeneric()) {
			return $this->changeBaseClass($classReflection);
		}

		return new self(
			$classReflection,
			$classReflection->typeMapToList($classReflection->getActiveTemplateTypeMap()),
			$this->subtractedType,
			$classReflection->varianceMapToList($classReflection->getCallSiteVarianceMap()),
		);
	}

	public function changeBaseClass(ClassReflection $classReflection): StaticType
	{
		if ($classReflection->getName() === $this->getClassName()) {
			return $this;
		}

		if (!$classReflection->isGeneric()) {
			return $this->keepingTypeArguments(new StaticType($classReflection));
		}

		$templateTags = $this->getClassReflection()->getTemplateTags();
		$i = 0;
		$indexedTypes = [];
		$indexedVariances = [];
		foreach (array_keys($templateTags) as $typeName) {
			if (!array_key_exists($i, $this->types)) {
				break;
			}
			if (!array_key_exists($i, $this->variances)) {
				break;
			}
			$indexedTypes[$typeName] = $this->types[$i];
			$indexedVariances[$typeName] = $this->variances[$i];
			$i++;
		}

		$newType = new GenericObjectType($classReflection->getName(), $classReflection->typeMapToList($classReflection->getTemplateTypeMap()));
		$ancestorType = $newType->getAncestorWithClassName($this->getClassName());
		if ($ancestorType === null) {
			return new self(
				$classReflection,
				$classReflection->typeMapToList($classReflection->getTemplateTypeMap()->resolveToBounds()),
				$this->subtractedType,
				$classReflection->varianceMapToList($classReflection->getCallSiteVarianceMap()),
			);
		}

		$ancestorClassReflection = $ancestorType->getClassReflection();
		if ($ancestorClassReflection === null) {
			return new self(
				$classReflection,
				$classReflection->typeMapToList($classReflection->getTemplateTypeMap()->resolveToBounds()),
				$this->subtractedType,
				$classReflection->varianceMapToList($classReflection->getCallSiteVarianceMap()),
			);
		}

		$newClassTypes = [];
		$newClassVariances = [];
		foreach ($ancestorClassReflection->getActiveTemplateTypeMap()->getTypes() as $typeName => $templateType) {
			if (!$templateType instanceof TemplateType) {
				continue;
			}

			if (!array_key_exists($typeName, $indexedTypes)) {
				continue;
			}

			$newClassTypes[$templateType->getName()] = $indexedTypes[$typeName];
			$newClassVariances[$templateType->getName()] = $indexedVariances[$typeName];
		}

		return $this->keepingTypeArguments(new self($classReflection, $classReflection->typeMapToList(new TemplateTypeMap($newClassTypes)), $this->subtractedType, $classReflection->varianceMapToList(new TemplateTypeVarianceMap($newClassVariances))));
	}

	/**
	 * A subclass that does not pass the type arguments on to the class, like
	 * `IntList implements Collection<int>` for `static<string>`, cannot hold them,
	 * so the type stays on the class: `Collection<string>` is all that is known.
	 */
	private function keepingTypeArguments(StaticType $changed): StaticType
	{
		$ancestor = $changed->getStaticObjectType()->getAncestorWithClassName($this->getClassName());
		if ($ancestor === null) {
			return $changed;
		}

		$ancestorReflection = $ancestor->getClassReflection();
		if ($ancestorReflection === null || !$ancestorReflection->isGeneric()) {
			return $changed;
		}

		// the class's own templates stand for what the subclass passes to them,
		// and so do the arguments left out
		$ancestorTypes = $ancestorReflection->typeMapToList($ancestorReflection->getActiveTemplateTypeMap());
		$templateNames = array_keys($this->getClassReflection()->getTemplateTags());
		$types = $ancestorTypes;
		foreach ($this->types as $i => $type) {
			if (
				$type instanceof TemplateType
				&& $type->getScope()->getClassName() === $this->getClassName()
				&& $type->getScope()->getFunctionName() === null
			) {
				$index = array_search($type->getName(), $templateNames, true);
				if ($index !== false && array_key_exists($index, $ancestorTypes)) {
					$type = $ancestorTypes[$index];
				}
			}
			$types[$i] = $type;
		}

		$requested = new GenericObjectType($this->getClassName(), $types, variances: $this->variances);
		if ($requested->isSuperTypeOf($ancestor)->yes()) {
			return $changed;
		}

		return $this;
	}

	public function isSuperTypeOf(Type $type): IsSuperTypeOfResult
	{
		if ($type instanceof CompoundType) {
			return $type->isSubTypeOf($this);
		}

		if ($type instanceof self) {
			return $this->getStaticObjectType()->isSuperTypeOf($type->getStaticObjectType());
		}

		return parent::isSuperTypeOf($type)->and(IsSuperTypeOfResult::createMaybe());
	}

	public function traverse(callable $cb): Type
	{
		$subtractedType = $this->getSubtractedType() !== null ? $cb($this->getSubtractedType()) : null;

		$typesChanged = false;
		$types = [];
		foreach ($this->types as $type) {
			$newType = $cb($type);
			$types[] = $newType;
			if ($newType === $type) {
				continue;
			}

			$typesChanged = true;
		}

		if ($subtractedType !== $this->getSubtractedType() || $typesChanged) {
			return new self(
				$this->classReflection,
				$types,
				$subtractedType,
				$this->variances,
			);
		}

		return $this;
	}

	public function traverseSimultaneously(Type $right, callable $cb): Type
	{
		if (!$right instanceof TypeWithClassName) {
			return $this;
		}

		$ancestor = $right->getAncestorWithClassName($this->getClassName());
		if (!$ancestor instanceof self) {
			return $this;
		}

		if (count($this->types) !== count($ancestor->types)) {
			return $this;
		}

		$typesChanged = false;
		$types = [];
		foreach ($this->types as $i => $leftType) {
			$rightType = $ancestor->types[$i];
			$newType = $cb($leftType, $rightType);
			$types[] = $newType;
			if ($newType === $leftType) {
				continue;
			}

			$typesChanged = true;
		}

		if ($typesChanged) {
			return new self(
				$this->classReflection,
				$types,
				null,
				$this->variances,
			);
		}

		return $this;
	}

	public function changeSubtractedType(?Type $subtractedType): Type
	{
		if ($subtractedType !== null) {
			$classReflection = $this->getClassReflection();
			if ($classReflection->getAllowedSubTypes() !== null) {
				$objectType = $this->getStaticObjectType()->changeSubtractedType($subtractedType);
				if ($objectType instanceof NeverType) {
					return $objectType;
				}

				if ($objectType instanceof ObjectType && $objectType->getSubtractedType() !== null) {
					return new self($classReflection, $this->types, $objectType->getSubtractedType(), $this->variances);
				}

				return TypeCombinator::intersect($this, $objectType);
			}
		}

		return new self(
			$this->classReflection,
			$this->types,
			$subtractedType,
			$this->variances,
		);
	}

	public function inferTemplateTypes(Type $receivedType): TemplateTypeMap
	{
		return $this->getStaticObjectType()->inferTemplateTypes($receivedType);
	}

	public function getReferencedTemplateTypes(TemplateTypeVariance $positionVariance): array
	{
		return $this->getStaticObjectType()->getReferencedTemplateTypes($positionVariance);
	}

	public function toPhpDocNode(): TypeNode
	{
		/** @var IdentifierTypeNode $parent */
		$parent = parent::toPhpDocNode();
		return new GenericTypeNode(
			$parent,
			array_map(static fn (Type $type) => $type->toPhpDocNode(), $this->types),
			array_map(static fn (TemplateTypeVariance $variance) => $variance->toPhpDocNodeVariance(), $this->variances),
		);
	}

	public function hasTemplateOrLateResolvableType(): bool
	{
		foreach ($this->types as $type) {
			if (!$type->hasTemplateOrLateResolvableType()) {
				continue;
			}

			return true;
		}

		if ($this->subtractedType === null) {
			return false;
		}

		return $this->subtractedType->hasTemplateOrLateResolvableType();
	}

	public function hasUnresolvedTemplateArgumentType(): bool
	{
		foreach ($this->types as $type) {
			if ($type->hasUnresolvedTemplateArgumentType()) {
				return true;
			}
		}

		return $this->subtractedType !== null && $this->subtractedType->hasUnresolvedTemplateArgumentType();
	}

}
