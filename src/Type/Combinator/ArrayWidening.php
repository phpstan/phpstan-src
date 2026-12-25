<?php declare(strict_types = 1);

namespace PHPStan\Type\Combinator;

use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\BenevolentUnionType;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantArrayTypeBuilder;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\UnionType;
use function count;

/**
 * Widening of array shapes, what TypeCombinator::widen() does to the arrays of
 * a union and to the values merged into a general array: while the types hold
 * more than ConstantArrayTypeBuilder::ARRAY_COUNT_LIMIT constant array values
 * or more than UNION_SHAPES_LIMIT shapes, the next step runs - the general arrays merge first, then the shapes fold,
 * keeping their keys, and then degrade to oversized general arrays. The steps
 * see the members of the unions of arrays among the types.
 *
 * @internal
 */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/ArrayWidening.cpp')]
final class ArrayWidening
{

	/**
	 * The most shapes a union keeps apart. Exact unions keep shapes that do not
	 * merge into one, so a list appended to in N branches would join N shapes of
	 * up to N keys - quadratic in the branches, while each stays far below
	 * ConstantArrayTypeBuilder::ARRAY_COUNT_LIMIT values.
	 */
	public const UNION_SHAPES_LIMIT = 16;

	/** @var list<WideningStep>|null */
	private static ?array $steps = null;

	/**
	 * @param list<Type> $types
	 * @return list<Type>
	 */
	public static function widen(array $types): array
	{
		if (self::isWithinLimit($types)) {
			return $types;
		}

		// the steps fold bare shapes, and the values merged into a general
		// array are often tagged unions of shapes - a union with members of
		// other kinds stays one type for OversizedArrayWidening to degrade
		$members = [];
		foreach ($types as $type) {
			if ($type instanceof UnionType && !$type instanceof BenevolentUnionType && !$type instanceof TemplateType && $type->isArray()->yes()) {
				foreach ($type->getTypes() as $member) {
					$members[] = $member;
				}
				continue;
			}
			$members[] = $type;
		}
		$types = $members;

		foreach (self::$steps ??= [
			new GeneralArrayWidening(),
			new SameKeysShapeWidening(),
			new SharedKeyShapeWidening(),
			new OversizedArrayWidening(),
		] as $step) {
			if (self::isWithinLimit($types)) {
				break;
			}
			$types = $step->apply($types);
		}

		return $types;
	}

	/** @param list<Type> $types */
	public static function isWithinLimit(array $types): bool
	{
		return self::countShapes($types) <= self::UNION_SHAPES_LIMIT
			&& TypeCombinator::countConstantArrayValueTypes($types) <= ConstantArrayTypeBuilder::ARRAY_COUNT_LIMIT;
	}

	/** Whether $type holds as many arrays and constant array values as $join does. */
	public static function isAsBigAs(Type $type, Type $join): bool
	{
		return count($type->getArrays()) >= count($join->getArrays())
			&& TypeCombinator::countConstantArrayValueTypes([$type]) >= TypeCombinator::countConstantArrayValueTypes([$join]);
	}

	/**
	 * A list with optional keys counts once per length it can have: appending
	 * to it gives a shape of each length, so folding the lists of a union into
	 * one with optional keys does not make it smaller to compute with.
	 *
	 * @param list<Type> $types
	 */
	private static function countShapes(array $types): int
	{
		$count = 0;
		foreach ($types as $type) {
			foreach ($type->getConstantArrays() as $shape) {
				$count += $shape->isList()->yes() ? count($shape->getOptionalKeys()) + 1 : 1;
			}
		}

		return $count;
	}

	/**
	 * The shape with its value types widened: merging shapes unions the values
	 * at each key, and those joins grow like any other.
	 */
	public static function widenValueTypes(ConstantArrayType $array): ConstantArrayType
	{
		$valueTypes = $array->getValueTypes();
		$changed = false;
		foreach ($valueTypes as $i => $valueType) {
			$widened = TypeCombinator::widen($valueType);
			if ($widened === $valueType) {
				continue;
			}
			$valueTypes[$i] = $widened;
			$changed = true;
		}
		if (!$changed) {
			return $array;
		}

		return new ConstantArrayType($array->getKeyTypes(), $valueTypes, $array->getNextAutoIndexes(), $array->getOptionalKeys(), $array->isList(), $array->getUnsealedTypes(), $array->isKeyOrderKnown());
	}

	/** The type as a bare shape, or null when it is not one. */
	public static function asShape(Type $type): ?ConstantArrayType
	{
		// a bare ConstantArrayType is the only type whose getConstantArrays() is itself
		$shapes = $type->getConstantArrays();
		return $shapes === [$type] ? $shapes[0] : null;
	}

}
