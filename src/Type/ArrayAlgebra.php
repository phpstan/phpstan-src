<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PHPStan\Turbo\ReferencedByTurboExtension;
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\Accessory\HasOffsetType;
use PHPStan\Type\Accessory\HasOffsetValueType;
use PHPStan\Type\Accessory\NonEmptyArrayType;
use PHPStan\Type\Accessory\OversizedArrayType;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantArrayTypeBuilder;
use PHPStan\Type\Generic\ArrayKeyTemplateHelper;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Generic\TemplateTypeFactory;
use function array_key_exists;
use function array_map;
use function array_merge;
use function array_pop;
use function count;
use function get_class;

/**
 * The intersections of an array with an accessory type that the array takes
 * in whole: the tryIntersect() of ConstantArrayType and OversizedArrayType.
 *
 * The intersections apply where neither side holds the other - where one does,
 * intersect() keeps the subtype as it is.
 *
 * @internal
 */
#[ReferencedByTurboExtension(key: 'arrayAlgebra')]
final class ArrayAlgebra
{

	/** The most shapes acceptsSplitConstantArray() splits a shape into. */
	private const SPLIT_SHAPES_LIMIT = 64;

	/**
	 * Whether each of the shapes the shape splits into is a subtype of a member
	 * of the union, where no member accepts the shape itself.
	 *
	 * ShapeUnionAlgebra::tryUnion() merges shapes that differ at one key into one
	 * shape, which a union of the shapes it merged no longer accepts member by
	 * member - UnionType::accepts() splits it back with this, as it accepts
	 * `array{int|string}` by `list<int>|list<string>`. Only a shape no member
	 * holds is split again, at its next key, so the shapes counted against
	 * SPLIT_SHAPES_LIMIT are those it builds, not the product over all keys:
	 * `array{type: 'a'|'b', f1: bool, f2: int<0, 100>}` is accepted by
	 * `array{type: 'a', f1: bool, f2: int<0, 100>}|array{type: 'b', f1: bool, f2: int<0, 100>}`
	 * once split at `type`.
	 */
	public static function acceptsSplitConstantArray(UnionType $union, ConstantArrayType $array): bool
	{
		$pending = [$array];
		$shapesCount = 1;
		while (($shape = array_pop($pending)) !== null) {
			$parts = self::splitConstantArrayAtFiniteValue($shape, self::SPLIT_SHAPES_LIMIT - $shapesCount + 1);
			if ($parts === null) {
				return false;
			}
			$shapesCount += count($parts) - 1;
			foreach ($parts as $part) {
				foreach ($union->getTypes() as $innerType) {
					if ($innerType->isSuperTypeOf($part)->yes()) {
						continue 2;
					}
				}
				$pending[] = $part;
			}
		}

		return true;
	}

	/**
	 * The shapes of a shape, one per value of its first key whose value is a
	 * union or has finitely many values, at most $maxShapes of them, or one per
	 * member of the union when it is not of finitely many values:
	 * `array{type: 'a'|'b', x: int}` is `array{type: 'a', x: int}` and
	 * `array{type: 'b', x: int}`, `array{bool}` is `array{true}` and
	 * `array{false}`, and `array{int|string}` is `array{int}` and `array{string}`.
	 *
	 * The values ShapeUnionAlgebra::tryUnion() unions at a key can normalize to a type
	 * that is not a union, such as `bool` from `true` and `false`, or
	 * `int<1, 3>` from `int<1, 2>` and `3`. Null when no key has such a value.
	 *
	 * @return list<ConstantArrayType>|null
	 */
	private static function splitConstantArrayAtFiniteValue(ConstantArrayType $array, int $maxShapes): ?array
	{
		$valueTypes = $array->getValueTypes();
		$splitIndex = null;
		$splitValues = [];
		foreach ($valueTypes as $i => $valueType) {
			// a split shape is accepted member by member, which splits the
			// arrays among its values again: arrays nested in each other
			// would split into exponentially many shapes
			if ($valueType instanceof TemplateType || !$valueType->isArray()->no()) {
				continue;
			}
			// unions of constant scalars, the values ShapeUnionAlgebra::tryUnion() unions at one key,
			// and the types they normalize to, such as bool, split into each value,
			// and other unions into their members
			if ($valueType instanceof UnionType && !$valueType->isConstantScalarValue()->yes()) {
				$finiteTypes = $valueType->getTypes();
			} else {
				$finiteTypes = $valueType->getFiniteTypes();
			}
			if (count($finiteTypes) < 2 || count($finiteTypes) > $maxShapes) {
				continue;
			}
			$splitIndex = $i;
			$splitValues = $finiteTypes;
			break;
		}
		if ($splitIndex === null) {
			return null;
		}

		$shapes = [];
		foreach ($splitValues as $splitValue) {
			$valueTypes[$splitIndex] = $splitValue;
			$shapes[] = new ConstantArrayType(
				$array->getKeyTypes(),
				$valueTypes,
				$array->getNextAutoIndexes(),
				$array->getOptionalKeys(),
				$array->isList(),
				$array->getUnsealedTypes(),
				$array->isKeyOrderKnown(),
			);
		}

		return $shapes;
	}

	/** @see Type::tryIntersect() */
	public static function tryIntersectConstantArray(ConstantArrayType $array, Type $otherType): ?Type
	{
		if ($otherType instanceof ConstantArrayType || $otherType instanceof ArrayType) {
			return self::tryIntersectShapeWithArray($array, $otherType);
		}
		if ($otherType instanceof IterableType) {
			return self::tryIntersectIterables($array, $otherType);
		}
		if (
			!$otherType instanceof HasOffsetType
			&& !$otherType instanceof HasOffsetValueType
			&& !$otherType instanceof AccessoryArrayListType
			&& !$otherType instanceof NonEmptyArrayType
		) {
			return null;
		}
		if (!self::overlapsWithoutContaining($array, $otherType)) {
			return null;
		}

		if ($otherType instanceof HasOffsetType) {
			return $array->makeOffsetRequired($otherType->getOffsetType());
		}

		if ($otherType instanceof AccessoryArrayListType) {
			return $array->makeList();
		}

		if ($otherType instanceof NonEmptyArrayType) {
			// the one key that can make it non-empty
			if (
				(count($array->getKeyTypes()) === 1 || $array->isList()->yes())
				&& $array->isOptionalKey(0)
				&& !$array->isUnsealed()->yes()
			) {
				return $array->makeOffsetRequired($array->getKeyTypes()[0]);
			}

			return null;
		}

		$offsetType = $otherType->getOffsetType();
		$valueType = TypeCombinator::intersect($array->getOffsetValueType($offsetType), $otherType->getValueType());
		if ($valueType instanceof NeverType) {
			return $valueType;
		}

		return $array->setOffsetValueType($offsetType, $valueType);
	}

	/**
	 * An array with a value of A or one of B at an offset is an array with a
	 * value of A|B there.
	 *
	 * @see Type::tryUnion()
	 */
	public static function tryUnionHasOffsetValue(HasOffsetValueType $type, Type $otherType): ?Type
	{
		if (!$otherType instanceof HasOffsetValueType || !$type->getOffsetType()->equals($otherType->getOffsetType())) {
			return null;
		}

		return new HasOffsetValueType($type->getOffsetType(), TypeCombinator::union($type->getValueType(), $otherType->getValueType()));
	}

	/**
	 * Two arrays or iterables neither holding the other are the one of the
	 * keys and the values both allow, and a general array is a list of the
	 * keys a list allows.
	 *
	 * @see Type::tryIntersect()
	 */
	public static function tryIntersectArray(ArrayType $array, Type $otherType): ?Type
	{
		if ($otherType instanceof ArrayType || $otherType instanceof IterableType) {
			return self::tryIntersectIterables($array, $otherType);
		}
		if (
			!$otherType instanceof AccessoryArrayListType
			|| get_class($array) !== ArrayType::class
			|| !self::overlapsNeitherContaining($array, $otherType)
			|| $otherType->getIterableKeyType()->isSuperTypeOf($array->getIterableKeyType())->yes()
		) {
			return null;
		}

		$keyType = TypeCombinator::intersect($array->getIterableKeyType(), $otherType->getIterableKeyType());
		if ($keyType instanceof NeverType) {
			return $keyType;
		}

		return TypeCombinator::intersect(new ArrayType($keyType, $array->getItemType()), $otherType);
	}

	/** @see Type::tryIntersect() */
	public static function tryIntersectIterable(IterableType $iterable, Type $otherType): ?Type
	{
		if (!$otherType instanceof ArrayType && !$otherType instanceof ConstantArrayType && !$otherType instanceof IterableType) {
			return null;
		}

		return self::tryIntersectIterables($iterable, $otherType);
	}

	/**
	 * Of an array or iterable and another, the one of the keys and the values
	 * both allow: an iterable of two iterables, an array otherwise.
	 */
	private static function tryIntersectIterables(ArrayType|ConstantArrayType|IterableType $type, ArrayType|ConstantArrayType|IterableType $otherType): ?Type
	{
		// two equal arrays or iterables hold each other: the other one stands
		// for both, as it does when a member holding another gives way to it
		if (
			get_class($type) === get_class($otherType)
			&& (get_class($type) === ArrayType::class || get_class($type) === IterableType::class)
			&& $type->equals($otherType)
		) {
			return $otherType;
		}

		if (!self::overlapsNeitherContaining($type, $otherType)) {
			return null;
		}

		if ($type instanceof TemplateType) {
			return $otherType instanceof TemplateType ? null : self::narrowBound($type, $otherType);
		}
		if ($otherType instanceof TemplateType) {
			return self::narrowBound($otherType, $type);
		}

		$keyType = TypeCombinator::intersect($otherType->getIterableKeyType(), $type->getKeyType());
		$itemType = TypeCombinator::intersect($otherType->getItemType(), $type->getItemType());
		if ($type instanceof IterableType && $otherType instanceof IterableType) {
			return new IterableType($keyType, $itemType);
		}

		return new ArrayType($keyType, $itemType);
	}

	/** The template with its bound narrowed to the other type, as T of A|B becomes T of A. */
	private static function narrowBound(TemplateType $type, Type $otherType): Type
	{
		return TemplateTypeFactory::create(
			$type->getScope(),
			$type->getName(),
			TypeCombinator::intersect($type->getBound(), $otherType),
			$type->getVariance(),
			$type->getStrategy(),
			$type->getDefault(),
		);
	}

	/**
	 * A shape and an array: the one the other holds, as both are compared
	 * anyway, and of two neither holding the other the shape with the values at
	 * its keys narrowed to the values the other array allows there, or never
	 * when one of its required keys cannot be there.
	 */
	private static function tryIntersectShapeWithArray(ConstantArrayType $constArray, Type $otherArray): ?Type
	{
		$isSuperTypeA = $otherArray->isSuperTypeOf($constArray);
		if ($isSuperTypeA->yes()) {
			return $constArray;
		}
		$isSuperTypeB = $constArray->isSuperTypeOf($otherArray);
		if ($isSuperTypeB->yes()) {
			return $otherArray;
		}
		if ($isSuperTypeA->no() && $isSuperTypeB->no()) {
			return null;
		}

		$otherConstantArray = $otherArray instanceof ConstantArrayType ? $otherArray : null;
		if (
			$otherConstantArray !== null
			&& !$constArray->isUnsealed()->maybe()
			&& !$otherConstantArray->isUnsealed()->maybe()
		) {
			$merged = self::intersectDefiniteConstantArrays($constArray, $otherConstantArray);
			if ($merged instanceof NeverType && $merged->getReason() === null) {
				$reasons = array_merge($isSuperTypeA->getReasons(), $isSuperTypeB->getReasons());
				if ($reasons !== []) {
					return new NeverType(reason: $reasons[0]);
				}
			}

			return $merged;
		}

		$newArray = ConstantArrayTypeBuilder::createEmpty();
		$newArray->makeKeyOrderKnown();
		// Preserve unsealed extras from the source shape so the
		// rebuild doesn't silently turn `array{k: int, ...} & X`
		// into a sealed `array{k: int}` — intersect with the other
		// side's iterable key/value so the open part keeps both
		// sides' refinements.
		$constUnsealed = $constArray->getUnsealedTypes();
		if ($constUnsealed !== null && $constArray->isUnsealed()->yes()) {
			$newUnsealedKey = TypeCombinator::intersect($constUnsealed[0], $otherArray->getIterableKeyType());
			$newUnsealedValue = TypeCombinator::intersect($constUnsealed[1], $otherArray->getIterableValueType());
			if (!$newUnsealedKey instanceof NeverType && !$newUnsealedValue instanceof NeverType) {
				$newArray->makeUnsealed($newUnsealedKey, $newUnsealedValue);
			}
		}
		$valueTypes = $constArray->getValueTypes();
		foreach ($constArray->getKeyTypes() as $k => $keyType) {
			$hasOffset = $otherArray->hasOffsetValueType($keyType);
			if ($hasOffset->no()) {
				// a shape that may have keys it does not list answers No for them too
				if ($otherConstantArray !== null && $otherConstantArray->isUnsealed()->maybe()) {
					$newArray->setOffsetValueType($keyType, $valueTypes[$k], $constArray->isOptionalKey($k));
					continue;
				}
				if (!$constArray->isOptionalKey($k)) {
					return new NeverType();
				}
				continue;
			}
			$newArray->setOffsetValueType(
				TypeCombinator::intersect($keyType, $otherArray->getIterableKeyType()),
				TypeCombinator::intersect($valueTypes[$k], $otherArray->getOffsetValueType($keyType)),
				$constArray->isOptionalKey($k) && !$hasOffset->yes(),
			);
		}
		if ($otherConstantArray !== null && $constArray->isUnsealed()->maybe()) {
			// keys the shape does not list keep the other shape's values
			$otherValueTypes = $otherConstantArray->getValueTypes();
			foreach ($otherConstantArray->getKeyTypes() as $k => $keyType) {
				if (!$constArray->hasOffsetValueType($keyType)->no()) {
					continue;
				}
				$newArray->setOffsetValueType($keyType, $otherValueTypes[$k], $otherConstantArray->isOptionalKey($k));
			}
		}
		$newArrayType = self::inKeyOrderOf($newArray->getArray(), $constArray, ...($otherConstantArray !== null ? [$otherConstantArray] : []));
		if ($constArray->isList()->yes()) {
			$newArrayType = TypeCombinator::intersect($newArrayType, new AccessoryArrayListType());
		}

		return $newArrayType;
	}

	private static function intersectDefiniteConstantArrays(ConstantArrayType $a, ConstantArrayType $b): Type
	{
		$aSealed = $a->isUnsealed()->no();
		$bSealed = $b->isUnsealed()->no();
		$aUnsealed = $a->getUnsealedDeclaredTypes();
		$bUnsealed = $b->getUnsealedDeclaredTypes();
		$bothUnsealed = !$aSealed && !$bSealed && $aUnsealed !== null && $bUnsealed !== null;

		$aKeyByValue = [];
		foreach ($a->getKeyTypes() as $k => $keyType) {
			$aKeyByValue[$keyType->getValue()] = $k;
		}
		$bKeyByValue = [];
		foreach ($b->getKeyTypes() as $k => $keyType) {
			$bKeyByValue[$keyType->getValue()] = $k;
		}

		if ($aSealed && $bSealed) {
			foreach ($aKeyByValue as $keyValue => $k) {
				if (!$a->isOptionalKey($k) && !array_key_exists($keyValue, $bKeyByValue)) {
					return new NeverType();
				}
			}
			foreach ($bKeyByValue as $keyValue => $k) {
				if (!$b->isOptionalKey($k) && !array_key_exists($keyValue, $aKeyByValue)) {
					return new NeverType();
				}
			}
		}

		$newArray = ConstantArrayTypeBuilder::createEmpty();
		$newArray->makeKeyOrderKnown();

		if ($bothUnsealed) {
			[$unsealedKey, $unsealedValue] = ArrayKeyTemplateHelper::intersectEntryTypes($aUnsealed, $bUnsealed);
			if ($unsealedKey instanceof NeverType || $unsealedValue instanceof NeverType) {
				return new NeverType();
			}
			$newArray->makeUnsealed($unsealedKey, $unsealedValue);
		} else {
			$never = new NeverType(true);
			$newArray->makeUnsealed($never, $never);
		}

		$resolveOtherValue = static function (ConstantArrayType $other, Type $keyType): ?Type {
			if ($other->hasOffsetValueType($keyType)->yes()) {
				return $other->getOffsetValueType($keyType);
			}
			$otherUnsealed = $other->getUnsealedTypes();
			if ($otherUnsealed === null) {
				return null;
			}
			[$unsealedKey, $unsealedValue] = $otherUnsealed;
			if ($unsealedKey instanceof NeverType && $unsealedKey->isExplicit()) {
				return null;
			}
			if ($unsealedKey->isSuperTypeOf($keyType)->no()) {
				return null;
			}
			// the value of the extras at the key, which their key may declare a template for
			return $other->getUnsealedDeclaredTypes() !== $otherUnsealed ? $other->getOffsetValueType($keyType) : $unsealedValue;
		};

		$keysToProcess = [];
		foreach ($aKeyByValue as $keyValue => $k) {
			$keysToProcess[$keyValue] = [$k, $bKeyByValue[$keyValue] ?? null];
		}
		foreach ($bKeyByValue as $keyValue => $k) {
			if (array_key_exists($keyValue, $keysToProcess)) {
				continue;
			}

			$keysToProcess[$keyValue] = [null, $k];
		}

		foreach ($keysToProcess as [$aIdx, $bIdx]) {
			if ($aIdx !== null && $bIdx !== null) {
				$keyType = $a->getKeyTypes()[$aIdx];
				$value = TypeCombinator::intersect($a->getValueTypes()[$aIdx], $b->getValueTypes()[$bIdx]);
				$optional = $a->isOptionalKey($aIdx) && $b->isOptionalKey($bIdx);
			} elseif ($aIdx !== null) {
				$keyType = $a->getKeyTypes()[$aIdx];
				$aValue = $a->getValueTypes()[$aIdx];
				$bValue = $resolveOtherValue($b, $keyType);
				if ($bValue === null) {
					if ($a->isOptionalKey($aIdx)) {
						continue;
					}
					return new NeverType();
				}
				$value = TypeCombinator::intersect($aValue, $bValue);
				$optional = $a->isOptionalKey($aIdx);
			} else {
				/** @var int<0, max> $bIdx */
				$keyType = $b->getKeyTypes()[$bIdx];
				$bValue = $b->getValueTypes()[$bIdx];
				$aValue = $resolveOtherValue($a, $keyType);
				if ($aValue === null) {
					if ($b->isOptionalKey($bIdx)) {
						continue;
					}
					return new NeverType();
				}
				$value = TypeCombinator::intersect($aValue, $bValue);
				$optional = $b->isOptionalKey($bIdx);
			}

			if ($value instanceof NeverType) {
				if ($optional) {
					continue;
				}
				return new NeverType();
			}
			$newArray->setOffsetValueType($keyType, $value, $optional);
		}

		$newArrayType = self::inKeyOrderOf($newArray->getArray(), $a, $b);
		// optional keys rebuilt one by one may each be left out alone, so the
		// builder cannot tell a list from the keys - the inputs can
		if ($a->isList()->yes() || $b->isList()->yes()) {
			$newArrayType = TypeCombinator::intersect($newArrayType, new AccessoryArrayListType());
		}

		return $newArrayType;
	}

	/**
	 * The intersection of shapes built key by key, with its keys in the order of a shape
	 * that knows it and lists them all.
	 */
	private static function inKeyOrderOf(Type $intersection, ConstantArrayType ...$shapes): Type
	{
		if (!$intersection->isConstantArray()->yes()) {
			return $intersection;
		}

		return TypeCombinator::union(...array_map(
			static fn (ConstantArrayType $array): ConstantArrayType => $array->inKeyOrderOf(...$shapes),
			$intersection->getConstantArrays(),
		));
	}

	/** @see Type::tryIntersect() */
	public static function tryIntersectOversizedArray(OversizedArrayType $array, Type $otherType): ?Type
	{
		// an oversized array no longer tracks its offsets
		if (!$otherType instanceof HasOffsetValueType || !self::overlapsWithoutContaining($array, $otherType)) {
			return null;
		}

		return $array;
	}

	private static function overlapsWithoutContaining(Type $array, Type $otherType): bool
	{
		return !$otherType->isSuperTypeOf($array)->yes() && $array->isSuperTypeOf($otherType)->maybe();
	}

	/** Whether the two types may have values in common and neither holds the other. */
	private static function overlapsNeitherContaining(Type $type, Type $otherType): bool
	{
		$isSuperType = $type->isSuperTypeOf($otherType);
		if ($isSuperType->yes()) {
			return false;
		}
		$isSubType = $otherType->isSuperTypeOf($type);

		return !$isSubType->yes() && ($isSuperType->maybe() || $isSubType->maybe());
	}

}
