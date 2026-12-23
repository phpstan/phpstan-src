<?php declare(strict_types = 1);

namespace PHPStan\Type\Accessory;

use ArrayAccess;
use PhpParser\Node\Identifier;
use PHPStan\Php\PhpVersion;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\ShouldNotHappenException;
use PHPStan\TrinaryLogic;
use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\AcceptsResult;
use PHPStan\Type\ArrayAlgebra;
use PHPStan\Type\ArrayType;
use PHPStan\Type\BooleanType;
use PHPStan\Type\CompoundType;
use PHPStan\Type\Constant\ConstantIntegerType;
use PHPStan\Type\Constant\ConstantStringType;
use PHPStan\Type\ConstantScalarType;
use PHPStan\Type\Enum\EnumCaseObjectType;
use PHPStan\Type\ErrorType;
use PHPStan\Type\GeneralizePrecision;
use PHPStan\Type\IntegerType;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\IsSuperTypeOfResult;
use PHPStan\Type\MixedType;
use PHPStan\Type\NativeTypePosition;
use PHPStan\Type\NeverType;
use PHPStan\Type\ObjectType;
use PHPStan\Type\ObjectWithoutClassType;
use PHPStan\Type\StaticTypeFactory;
use PHPStan\Type\StringType;
use PHPStan\Type\Traits\MaybeArrayTypeTrait;
use PHPStan\Type\Traits\MaybeCallableTypeTrait;
use PHPStan\Type\Traits\MaybeIterableTypeTrait;
use PHPStan\Type\Traits\MaybeObjectTypeTrait;
use PHPStan\Type\Traits\MaybeStringTypeTrait;
use PHPStan\Type\Traits\NonGeneralizableTypeTrait;
use PHPStan\Type\Traits\NonGenericTypeTrait;
use PHPStan\Type\Traits\OperatorTypeTrait;
use PHPStan\Type\Traits\TruthyBooleanTypeTrait;
use PHPStan\Type\Traits\UndecidedComparisonCompoundTypeTrait;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeKind;
use PHPStan\Type\UnionType;
use PHPStan\Type\VerbosityLevel;
use function spl_object_id;
use function sprintf;
use function strtolower;
use function strtoupper;
use const CASE_LOWER;
use const CASE_UPPER;

#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/HasOffsetValueType.cpp')]
class HasOffsetValueType implements CompoundType, AccessoryType
{

	use MaybeArrayTypeTrait;
	use MaybeCallableTypeTrait;
	use MaybeIterableTypeTrait;
	use MaybeObjectTypeTrait;
	use MaybeStringTypeTrait;
	use TruthyBooleanTypeTrait;
	use NonGenericTypeTrait;
	use UndecidedComparisonCompoundTypeTrait;
	use NonGeneralizableTypeTrait;
	use OperatorTypeTrait;

	public function __construct(private ConstantStringType|ConstantIntegerType $offsetType, private Type $valueType)
	{
	}

	/** @var array<int, Type> */
	private array $generalizedTypes = [];

	public function generalize(GeneralizePrecision $precision): Type
	{
		// Immutable, so it generalizes the same way every time - remembered
		// because a member shared by several nested types is otherwise
		// generalized once per path leading to it (see ConstantArrayType::generalize()).
		return $this->generalizedTypes[spl_object_id($precision)] ??= $this->traverse(static fn (Type $type) => $type->generalize($precision));
	}

	public function getOffsetType(): ConstantStringType|ConstantIntegerType
	{
		return $this->offsetType;
	}

	public function getValueType(): Type
	{
		return $this->valueType;
	}

	public function getReferencedClasses(): array
	{
		return [];
	}

	public function getObjectClassNames(): array
	{
		return [];
	}

	public function getObjectClassReflections(): array
	{
		return [];
	}

	public function accepts(Type $type, bool $strictTypes): AcceptsResult
	{
		if ($type instanceof CompoundType) {
			return $type->isAcceptedBy($this, $strictTypes);
		}

		return new AcceptsResult(
			$type->isOffsetAccessible()
				->and($type->hasOffsetValueType($this->offsetType))
				->and($this->valueType->accepts($type->getOffsetValueType($this->offsetType), $strictTypes)->result),
			[],
		);
	}

	public function isSuperTypeOf(Type $type): IsSuperTypeOfResult
	{
		if ($this->equals($type)) {
			return IsSuperTypeOfResult::createYes();
		}

		$result = IsSuperTypeOfResult::createFromTrinaryLogic($type->isOffsetAccessible()->and($type->hasOffsetValueType($this->offsetType)));

		return $result
			->and($this->valueType->isSuperTypeOf($type->getOffsetValueType($this->offsetType)));
	}

	public function isSubTypeOf(Type $otherType): IsSuperTypeOfResult
	{
		if ($otherType instanceof UnionType || $otherType instanceof IntersectionType) {
			return $otherType->isSuperTypeOf($this);
		}

		$result = IsSuperTypeOfResult::createFromTrinaryLogic(
			$otherType->isOffsetAccessible()
				->and($otherType->hasOffsetValueType($this->offsetType))
				->and($otherType instanceof self ? TrinaryLogic::createYes() : TrinaryLogic::createMaybe()),
		);

		return $result
			->and($otherType->getOffsetValueType($this->offsetType)->isSuperTypeOf($this->valueType));
	}

	public function isAcceptedBy(Type $acceptingType, bool $strictTypes): AcceptsResult
	{
		return $this->isSubTypeOf($acceptingType)->toAcceptsResult();
	}

	public function equals(Type $type): bool
	{
		return $type instanceof self
			&& $this->offsetType->equals($type->offsetType)
			&& $this->valueType->equals($type->valueType);
	}

	public function describe(VerbosityLevel $level): string
	{
		return sprintf('hasOffsetValue(%s, %s)', $this->offsetType->describe($level), $this->valueType->describe($level));
	}

	public function isOffsetAccessible(): TrinaryLogic
	{
		return TrinaryLogic::createYes();
	}

	public function isOffsetAccessLegal(): TrinaryLogic
	{
		return TrinaryLogic::createYes();
	}

	public function hasOffsetValueType(Type $offsetType): TrinaryLogic
	{
		$arrayKeyType = $offsetType->toArrayKey();
		if ($arrayKeyType->isConstantScalarValue()->yes() && $arrayKeyType->equals($this->offsetType)) {
			return TrinaryLogic::createYes();
		}

		return TrinaryLogic::createMaybe();
	}

	public function getOffsetValueType(Type $offsetType): Type
	{
		$arrayKeyType = $offsetType->toArrayKey();
		if ($arrayKeyType->isConstantScalarValue()->yes() && $arrayKeyType->equals($this->offsetType)) {
			return $this->valueType;
		}

		return new MixedType();
	}

	public function setOffsetValueType(?Type $offsetType, Type $valueType, bool $unionValues = true): Type
	{
		if ($offsetType === null) {
			return $this;
		}

		if (!$offsetType->equals($this->offsetType)) {
			return $this;
		}

		if (!$offsetType instanceof ConstantIntegerType && !$offsetType instanceof ConstantStringType) {
			throw new ShouldNotHappenException();
		}

		return new self($offsetType, $valueType);
	}

	public function setExistingOffsetValueType(Type $offsetType, Type $valueType): Type
	{
		if (!$offsetType->equals($this->offsetType)) {
			return $this;
		}

		return new self($this->offsetType, $valueType);
	}

	public function unsetOffset(Type $offsetType): Type
	{
		if ($this->offsetType->isSuperTypeOf($offsetType)->yes()) {
			return new ErrorType();
		}
		return $this;
	}

	public function tryRemove(Type $typeToRemove): ?Type
	{
		// Only reachable through TypeCombinator::remove(), which short-circuits the
		// full-overlap case to NeverType and the disjoint case to the unchanged type
		// before delegating here. So when we get here the value types always partially
		// overlap and removing $typeToRemove's value type genuinely narrows ours.
		if ($typeToRemove instanceof self && $this->offsetType->equals($typeToRemove->getOffsetType())) {
			return new self(
				$this->offsetType,
				TypeCombinator::remove($this->valueType, $typeToRemove->getValueType()),
			);
		}

		return null;
	}

	public function getKeysArrayFiltered(Type $filterValueType, TrinaryLogic $strict): Type
	{
		return $this->getKeysArray();
	}

	public function getKeysArray(): Type
	{
		return new NonEmptyArrayType();
	}

	public function getValuesArray(): Type
	{
		return new NonEmptyArrayType();
	}

	public function chunkArray(Type $lengthType, TrinaryLogic $preserveKeys): Type
	{
		return new NonEmptyArrayType();
	}

	public function fillKeysArray(Type $valueType): Type
	{
		return new NonEmptyArrayType();
	}

	public function flipArray(): Type
	{
		$valueType = $this->valueType->toArrayKey();
		if ($valueType instanceof ConstantIntegerType || $valueType instanceof ConstantStringType) {
			return new self($valueType, $this->offsetType);
		}

		return new MixedType();
	}

	public function intersectKeyArray(Type $otherArraysType): Type
	{
		if ($otherArraysType->hasOffsetValueType($this->offsetType)->yes()) {
			return $this;
		}

		return new MixedType();
	}

	public function reverseArray(TrinaryLogic $preserveKeys): Type
	{
		if ($preserveKeys->yes()) {
			return $this;
		}

		return new NonEmptyArrayType();
	}

	public function searchArray(Type $needleType, ?TrinaryLogic $strict = null): Type
	{
		$strict ??= TrinaryLogic::createMaybe();
		if (
			$needleType instanceof ConstantScalarType && $this->valueType instanceof ConstantScalarType
			&& (
				$needleType->getValue() === $this->valueType->getValue()
				// @phpstan-ignore equal.notAllowed
				|| ($strict->no() && $needleType->getValue() == $this->valueType->getValue()) // phpcs:ignore
			)
		) {
			return new UnionType([
				new IntegerType(),
				new StringType(),
			]);
		}

		return new MixedType();
	}

	public function shuffleArray(): Type
	{
		return new NonEmptyArrayType();
	}

	public function sliceArray(Type $offsetType, Type $lengthType, TrinaryLogic $preserveKeys): Type
	{
		// the offset of a slice is a position, which tells nothing about the key at it
		if ((new ConstantIntegerType(0))->isSuperTypeOf($offsetType)->yes() && $lengthType->isNull()->yes()) {
			return $preserveKeys->yes() || $this->offsetType->isInteger()->no()
				? TypeCombinator::intersect($this, new NonEmptyArrayType())
				: new NonEmptyArrayType();
		}

		return new MixedType();
	}

	public function spliceArray(Type $offsetType, Type $lengthType, Type $replacementType): Type
	{
		if ((new ConstantIntegerType(0))->isSuperTypeOf($lengthType)->yes()) {
			// nothing is removed, but integer keys are renumbered
			return $this->offsetType->isInteger()->no() ? $this : new NonEmptyArrayType();
		}

		return new MixedType();
	}

	public function truncateListToSize(Type $sizeType): Type
	{
		// `HasOffsetValueType` is metadata about a specific key — independent
		// of the array's overall size constraint.
		return $this;
	}

	public function makeListMaybe(): Type
	{
		// Knowing a specific offset/value is independent of list-ness.
		return $this;
	}

	public function mapValueType(callable $cb): Type
	{
		// The assertion is "offset X has value V"; after the transform
		// the value at X is `cb(V)`.
		return new self($this->offsetType, $cb($this->valueType));
	}

	public function mapKeyType(callable $cb): Type
	{
		// The offset itself is unaffected; passes through.
		return $this;
	}

	public function makeAllArrayKeysOptional(): Type
	{
		return new MixedType();
	}

	public function changeKeyCaseArray(?int $case): Type
	{
		if (!$this->offsetType instanceof ConstantStringType) {
			return $this;
		}

		$value = $this->offsetType->getValue();
		if ($case === CASE_LOWER) {
			return new self(new ConstantStringType(strtolower($value)), $this->valueType);
		}
		if ($case === CASE_UPPER) {
			return new self(new ConstantStringType(strtoupper($value)), $this->valueType);
		}

		// Unknown case → drop the specific-offset assertion.
		return new MixedType();
	}

	public function filterArrayRemovingFalsey(): Type
	{
		$falseyTypes = StaticTypeFactory::falsey();
		$isFalsey = $falseyTypes->isSuperTypeOf($this->valueType);
		if ($isFalsey->yes()) {
			// Definitely filtered out — the offset assertion no longer holds.
			return new MixedType();
		}
		if ($isFalsey->no()) {
			// Definitely survives.
			return $this;
		}
		// Maybe filtered: drop the specific-value assertion.
		return new MixedType();
	}

	public function isIterableAtLeastOnce(): TrinaryLogic
	{
		return TrinaryLogic::createYes();
	}

	public function isList(): TrinaryLogic
	{
		if ($this->offsetType->isString()->yes()) {
			return TrinaryLogic::createNo();
		}

		return TrinaryLogic::createMaybe();
	}

	public function getKindMask(): int
	{
		return TypeKind::STRING | TypeKind::ARRAY | TypeKind::OBJECT;
	}

	public function isNull(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isConstantValue(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isConstantScalarValue(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function getConstantScalarTypes(): array
	{
		return [];
	}

	public function getConstantScalarValues(): array
	{
		return [];
	}

	public function isTrue(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isFalse(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isBoolean(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isFloat(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function isInteger(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function getClassStringObjectType(): Type
	{
		return new ObjectWithoutClassType();
	}

	public function getObjectTypeOrClassStringObjectType(): Type
	{
		return new ObjectWithoutClassType();
	}

	public function isVoid(): TrinaryLogic
	{
		return TrinaryLogic::createNo();
	}

	public function looseCompare(Type $type, PhpVersion $phpVersion): BooleanType
	{
		return new BooleanType();
	}

	public function toNumber(): Type
	{
		return new ErrorType();
	}

	public function toBitwiseNotType(): Type
	{
		return new ErrorType();
	}

	public function toAbsoluteNumber(): Type
	{
		return new ErrorType();
	}

	public function toInteger(): Type
	{
		return new ErrorType();
	}

	public function toFloat(): Type
	{
		return new ErrorType();
	}

	public function toString(): Type
	{
		return new ErrorType();
	}

	public function toArray(): Type
	{
		return new MixedType();
	}

	public function toArrayKey(): Type
	{
		return new ErrorType();
	}

	public function toCoercedArgumentType(bool $strictTypes): Type
	{
		return $this;
	}

	public function getEnumCases(): array
	{
		return [];
	}

	public function getEnumCaseObject(): ?EnumCaseObjectType
	{
		return null;
	}

	public function traverse(callable $cb): Type
	{
		$newValueType = $cb($this->valueType);
		if ($newValueType === $this->valueType) {
			return $this;
		}

		return new self($this->offsetType, $newValueType);
	}

	public function traverseSimultaneously(Type $right, callable $cb): Type
	{
		$newValueType = $cb($this->valueType, $right->getOffsetValueType($this->offsetType));
		if ($newValueType === $this->valueType) {
			return $this;
		}

		return new self($this->offsetType, $newValueType);
	}

	public function arithmeticPower(Type $exponent, PhpVersion $phpVersion): Type
	{
		return new ErrorType();
	}

	public function getFiniteTypes(): array
	{
		return [];
	}

	public function getDefaultBaseType(): Type
	{
		return new UnionType([
			new ArrayType(new MixedType(), new MixedType()),
			new ObjectType(ArrayAccess::class),
		]);
	}

	public function toPhpDocNode(): TypeNode
	{
		return new IdentifierTypeNode(''); // no PHPDoc representation
	}

	public function toNativePhpTypeNode(NativeTypePosition $position)
	{
		return $position->isArrayAllowed() ? new Identifier('array') : null;
	}

	public function hasTemplateOrLateResolvableType(): bool
	{
		return $this->offsetType->hasTemplateOrLateResolvableType() || $this->valueType->hasTemplateOrLateResolvableType();
	}

	public function hasUnresolvedTemplateArgumentType(): bool
	{
		return $this->offsetType->hasUnresolvedTemplateArgumentType() || $this->valueType->hasUnresolvedTemplateArgumentType();
	}

	public function tryUnion(Type $otherType): ?Type
	{
		return ArrayAlgebra::tryUnionHasOffsetValue($this, $otherType);
	}

	public function tryIntersect(Type $otherType): ?Type
	{
		// an offset of no value is of no array
		if ($this->valueType instanceof NeverType) {
			return new NeverType();
		}

		return null;
	}

}
