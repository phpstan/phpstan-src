<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeVariance;
use PHPStan\Type\Traits\LateResolvableTypeTrait;
use PHPStan\Type\Traits\NonGeneralizableTypeTrait;
use function count;
use function sprintf;

/** @api */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/ValueOfType.cpp')]
final class ValueOfType implements CompoundType, LateResolvableType
{

	use LateResolvableTypeTrait;
	use NonGeneralizableTypeTrait;

	public function __construct(private Type $type)
	{
	}

	public function getReferencedClasses(): array
	{
		return $this->type->getReferencedClasses();
	}

	public function getReferencedTemplateTypes(TemplateTypeVariance $positionVariance): array
	{
		return $this->type->getReferencedTemplateTypes($positionVariance);
	}

	public function equals(Type $type): bool
	{
		return $type instanceof self
			&& $this->type->equals($type->type);
	}

	public function describe(VerbosityLevel $level): string
	{
		return sprintf('value-of<%s>', $this->type->describe($level));
	}

	public function isResolvable(): bool
	{
		return !TypeUtils::containsTemplateType($this->type);
	}

	protected function getResult(): Type
	{
		if ($this->type->isEnum()->yes()) {
			$backedEnumType = new ObjectType('BackedEnum');

			$members = $this->type instanceof UnionType ? $this->type->getTypes() : [$this->type];

			$valueTypes = [];
			$hasBackedInterfacePart = false;
			foreach ($members as $member) {
				$memberCases = $member->getEnumCases();
				foreach ($memberCases as $enumCase) {
					$valueType = $enumCase->getBackingValueType();
					if ($valueType === null) {
						continue;
					}

					$valueTypes[] = $valueType;
				}

				if (
					$member instanceof TemplateType
					&& $backedEnumType->isSuperTypeOf($member->getBound())->yes()
				) {
					$hasBackedInterfacePart = true;
					continue;
				}

				if ($memberCases !== []) {
					// the cases of a concrete enum already enumerate its values
					continue;
				}

				$objectReflections = $member->getObjectClassReflections();
				$hasConcreteEnum = false;
				foreach ($objectReflections as $objectReflection) {
					if ($objectReflection->isEnum()) {
						$hasConcreteEnum = true;
						break;
					}
				}
				if ($hasConcreteEnum) {
					// a concrete enum without cases has no values
					continue;
				}

				foreach ($objectReflections as $objectReflection) {
					// an interface extending BackedEnum (or BackedEnum itself) can only ever be
					// implemented by backed enums, whose backing values are integers or strings;
					// inside an intersection one such member is enough, as the intersection
					// does not widen the enum side
					if ($backedEnumType->isSuperTypeOf(new ObjectType($objectReflection->getName()))->yes()) {
						$hasBackedInterfacePart = true;
						break;
					}
				}
			}

			if ($hasBackedInterfacePart) {
				$valueTypes[] = new IntegerType();
				$valueTypes[] = new StringType();
			}

			if (count($valueTypes) === 0) {
				return new NeverType();
			}
			if (count($valueTypes) === 1) {
				return $valueTypes[0];
			}

			// deduplication and absorption only matter when several members or the
			// int|string part contribute overlapping types
			if (!$hasBackedInterfacePart && count($members) === 1) {
				return new UnionType($valueTypes);
			}

			return TypeCombinator::union(...$valueTypes);
		}

		return $this->type->getIterableValueType();
	}

	/**
	 * @param callable(Type): Type $cb
	 */
	public function traverse(callable $cb): Type
	{
		$type = $cb($this->type);

		if ($this->type === $type) {
			return $this;
		}

		return new self($type);
	}

	public function traverseSimultaneously(Type $right, callable $cb): Type
	{
		if (!$right instanceof self) {
			return $this;
		}

		$type = $cb($this->type, $right->type);

		if ($this->type === $type) {
			return $this;
		}

		return new self($type);
	}

	public function toPhpDocNode(): TypeNode
	{
		return new GenericTypeNode(new IdentifierTypeNode('value-of'), [$this->type->toPhpDocNode()]);
	}

}
