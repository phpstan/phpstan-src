<?php declare(strict_types = 1);

namespace PHPStan\Reflection\Type;

use PHPStan\DependencyInjection\BleedingEdgeToggle;
use PHPStan\Reflection\ClassReflection;
use PHPStan\Reflection\ExtendedMethodReflection;
use PHPStan\Reflection\ExtendedPropertyReflection;
use PHPStan\ShouldNotHappenException;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ReferencedByTurboExtension;
use PHPStan\Type\NeverType;
use PHPStan\Type\NonAcceptingNeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function array_map;
use function count;
use function implode;

#[ReferencedByTurboExtension(key: 'unionTypePropertyReflection')]
final class UnionTypePropertyReflection implements ExtendedPropertyReflection
{

	private ?ExtendedPropertyReflection $mostRestrictive = null;

	/**
	 * @param non-empty-list<ExtendedPropertyReflection> $properties
	 */
	public function __construct(private array $properties)
	{
	}

	/**
	 * @return non-empty-list<ExtendedPropertyReflection>
	 */
	public function getProperties(): array
	{
		return $this->properties;
	}

	public function getName(): string
	{
		return $this->properties[0]->getName();
	}

	public function getDeclaringClass(): ClassReflection
	{
		if (!BleedingEdgeToggle::isBleedingEdge()) {
			return $this->properties[0]->getDeclaringClass();
		}

		return $this->getMostRestrictive()->getDeclaringClass();
	}

	public function isStatic(): bool
	{
		return $this->computeResult(static fn (ExtendedPropertyReflection $property) => $property->isStatic());
	}

	public function isPrivate(): bool
	{
		if (!BleedingEdgeToggle::isBleedingEdge()) {
			return $this->computeResult(static fn (ExtendedPropertyReflection $property) => $property->isPrivate());
		}

		return $this->getMostRestrictive()->isPrivate();
	}

	public function isPublic(): bool
	{
		if (!BleedingEdgeToggle::isBleedingEdge()) {
			return $this->computeResult(static fn (ExtendedPropertyReflection $property) => $property->isPublic());
		}

		return $this->getMostRestrictive()->isPublic();
	}

	public function isDeprecated(): TrinaryLogic
	{
		return TrinaryLogic::lazyExtremeIdentity($this->properties, static fn (ExtendedPropertyReflection $propertyReflection): TrinaryLogic => $propertyReflection->isDeprecated());
	}

	public function getDeprecatedDescription(): ?string
	{
		$descriptions = [];
		foreach ($this->properties as $property) {
			if (!$property->isDeprecated()->yes()) {
				continue;
			}
			$description = $property->getDeprecatedDescription();
			if ($description === null) {
				continue;
			}

			$descriptions[] = $description;
		}

		if (count($descriptions) === 0) {
			return null;
		}

		return implode(' ', $descriptions);
	}

	public function isInternal(): TrinaryLogic
	{
		return TrinaryLogic::lazyExtremeIdentity($this->properties, static fn (ExtendedPropertyReflection $propertyReflection): TrinaryLogic => $propertyReflection->isInternal());
	}

	public function getDocComment(): ?string
	{
		return null;
	}

	public function hasPhpDocType(): bool
	{
		return $this->computeResult(static fn (ExtendedPropertyReflection $property) => $property->hasPhpDocType());
	}

	public function getPhpDocType(): Type
	{
		return TypeCombinator::union(...array_map(static fn (ExtendedPropertyReflection $property): Type => $property->getPhpDocType(), $this->properties));
	}

	public function hasNativeType(): bool
	{
		return $this->computeResult(static fn (ExtendedPropertyReflection $property) => $property->hasNativeType());
	}

	public function getNativeType(): Type
	{
		return TypeCombinator::union(...array_map(static fn (ExtendedPropertyReflection $property): Type => $property->getNativeType(), $this->properties));
	}

	public function getReadableType(): Type
	{
		return TypeCombinator::union(...array_map(static fn (ExtendedPropertyReflection $property): Type => $property->getReadableType(), $this->properties));
	}

	public function getWritableType(): Type
	{
		$writableTypes = array_map(static fn (ExtendedPropertyReflection $property): Type => $property->getWritableType(), $this->properties);
		if (!BleedingEdgeToggle::isBleedingEdge()) {
			return TypeCombinator::union(...$writableTypes);
		}

		foreach ($writableTypes as $type) {
			if ($type instanceof NeverType) {
				return TypeCombinator::intersect(...$writableTypes);
			}
		}

		// the value has to suit the property of every member; intersecting the types one at
		// a time stops at the first members no value suits together, such as the values of
		// an enum's cases, instead of pairing every member with every other one
		$writableType = $writableTypes[0];
		for ($i = 1, $count = count($writableTypes); $i < $count; $i++) {
			$writableType = TypeCombinator::intersect($writableType, $writableTypes[$i]);
			if ($writableType instanceof NeverType) {
				// no value suits every member; an implicit never would accept anything
				return new NonAcceptingNeverType();
			}
		}

		return $writableType;
	}

	public function canChangeTypeAfterAssignment(): bool
	{
		return $this->computeResult(static fn (ExtendedPropertyReflection $property) => $property->canChangeTypeAfterAssignment());
	}

	public function isReadable(): bool
	{
		return $this->computeResult(static fn (ExtendedPropertyReflection $property) => $property->isReadable());
	}

	public function isWritable(): bool
	{
		return $this->computeResult(static fn (ExtendedPropertyReflection $property) => $property->isWritable());
	}

	/**
	 * @param callable(ExtendedPropertyReflection): bool $cb
	 */
	private function computeResult(callable $cb): bool
	{
		$result = true;
		foreach ($this->properties as $property) {
			$result = $result && $cb($property);
		}

		return $result;
	}

	public function isAbstract(): TrinaryLogic
	{
		return TrinaryLogic::lazyExtremeIdentity($this->properties, static fn (ExtendedPropertyReflection $propertyReflection): TrinaryLogic => $propertyReflection->isAbstract());
	}

	public function isFinalByKeyword(): TrinaryLogic
	{
		return TrinaryLogic::lazyExtremeIdentity($this->properties, static fn (ExtendedPropertyReflection $propertyReflection): TrinaryLogic => $propertyReflection->isFinalByKeyword());
	}

	public function isFinal(): TrinaryLogic
	{
		return TrinaryLogic::lazyExtremeIdentity($this->properties, static fn (ExtendedPropertyReflection $propertyReflection): TrinaryLogic => $propertyReflection->isFinal());
	}

	public function isVirtual(): TrinaryLogic
	{
		return TrinaryLogic::lazyExtremeIdentity($this->properties, static fn (ExtendedPropertyReflection $propertyReflection): TrinaryLogic => $propertyReflection->isVirtual());
	}

	public function hasHook(string $hookType): bool
	{
		return $this->computeResult(static fn (ExtendedPropertyReflection $property) => $property->hasHook($hookType));
	}

	public function getHook(string $hookType): ExtendedMethodReflection
	{
		$hooks = [];
		foreach ($this->properties as $property) {
			if (!$property->hasHook($hookType)) {
				continue;
			}

			$hooks[] = $property->getHook($hookType);
		}

		if (count($hooks) === 0) {
			throw new ShouldNotHappenException();
		}

		if (count($hooks) === 1) {
			return $hooks[0];
		}

		return new UnionTypeMethodReflection($hooks[0]->getName(), $hooks);
	}

	public function isProtectedSet(): bool
	{
		if (!BleedingEdgeToggle::isBleedingEdge()) {
			return $this->computeResult(static fn (ExtendedPropertyReflection $property) => $property->isProtectedSet());
		}

		return $this->getMostRestrictive()->isProtectedSet();
	}

	public function isPrivateSet(): bool
	{
		if (!BleedingEdgeToggle::isBleedingEdge()) {
			return $this->computeResult(static fn (ExtendedPropertyReflection $property) => $property->isPrivateSet());
		}

		return $this->getMostRestrictive()->isPrivateSet();
	}

	public function getAttributes(): array
	{
		return $this->properties[0]->getAttributes();
	}

	public function isDummy(): TrinaryLogic
	{
		return TrinaryLogic::lazyExtremeIdentity($this->properties, static fn (ExtendedPropertyReflection $propertyReflection): TrinaryLogic => $propertyReflection->isDummy());
	}

	/** The member whose visibility stands for the union, found once (see UnionTypeMemberVisibility). */
	private function getMostRestrictive(): ExtendedPropertyReflection
	{
		return $this->mostRestrictive ??= UnionTypeMemberVisibility::getMostRestrictive($this->properties);
	}

}
