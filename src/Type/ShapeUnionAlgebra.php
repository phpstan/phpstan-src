<?php declare(strict_types = 1);

namespace PHPStan\Type;

use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\Combinator\SingleValueUnionRule;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Generic\TemplateType;
use function array_flip;
use function count;
use function min;

/**
 * The union of two shapes as one shape: the tryUnion() of ConstantArrayType,
 * and the merge of two shapes beside the empty array in a union.
 *
 * @internal
 */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../turbo-ext/src/ShapeUnionAlgebra.cpp')]
final class ShapeUnionAlgebra
{

	/** The most optional keys whose sets tryUnionBesideEmptyArray() counts in an integer. */
	private const KEY_SETS_COUNTED_LIMIT = 62;

	/**
	 * The union of two shapes as one shape when that loses nothing: when one
	 * holds the other, or when they differ at a single key only - in its value,
	 * whether it is optional, or whether it is there at all - where the merged
	 * shape has the union of the values, optional unless both require it.
	 * Shapes differing at more keys stay a tagged union.
	 *
	 * An empty array merges only into a shape that already holds it:
	 * `array{}|array{a: int}` keeps it apart. Operations on a shape, such as
	 * appending to a list, are exact on each member of a union but not on
	 * optional keys, and `$a = []; if (...) { $a[] = 1; }` is the most common
	 * union of shapes.
	 *
	 * Shapes with unsealed extras are left to TypeCombinator.
	 *
	 * @see Type::tryUnion()
	 */
	public static function tryUnion(ConstantArrayType $array, Type $otherType): ?Type
	{
		// a bare ConstantArrayType is the only type whose getConstantArrays() is itself
		$otherShapes = $otherType->getConstantArrays();
		if ($otherShapes !== [$otherType]) {
			return null;
		}
		$otherType = $otherShapes[0];
		if (
			$array instanceof TemplateType
			|| $otherType instanceof TemplateType
			|| $array->isUnsealed()->yes()
			|| $otherType->isUnsealed()->yes()
		) {
			return null;
		}

		// literal arrays with their keys in different orders merge as shapes whose keys come in any order
		if ($array->isKeyOrderKnown() && $otherType->isKeyOrderKnown() && !$array->sharesKeyOrderWith($otherType)) {
			$unorderedArray = $array->forgetKeyOrder();
			$unorderedOther = $otherType->forgetKeyOrder();
			if ($unorderedArray->isKeyOrderKnown() && $unorderedOther->isKeyOrderKnown()) {
				return null;
			}

			return self::tryUnion($unorderedArray, $unorderedOther);
		}

		// $bigger has every key of $smaller, or they cannot merge
		[$bigger, $smaller] = count($array->getKeyTypes()) >= count($otherType->getKeyTypes())
			? [$array, $otherType]
			: [$otherType, $array];
		$smallerKeys = [];
		foreach ($smaller->getKeyTypes() as $j => $keyType) {
			$smallerKeys[$keyType->getValue()] = $j;
		}

		$smallerValueTypes = $smaller->getValueTypes();
		$biggerValueTypes = $bigger->getValueTypes();
		$matchedKeys = 0;
		$differingKeys = 0;
		// a key of $bigger only it requires keeps it from holding $smaller
		$biggerRequiresOtherKey = false;
		// two different single values at a key keep either from holding the other
		$hasDifferentValues = false;
		// the keys both have, but with other values or one optional, by the index in $bigger to that in $smaller
		$differingMatchedKeys = [];
		foreach ($bigger->getKeyTypes() as $i => $keyType) {
			$j = $smallerKeys[$keyType->getValue()] ?? null;
			if ($j === null) {
				$differingKeys++;
				$biggerRequiresOtherKey = $biggerRequiresOtherKey || !$bigger->isOptionalKey($i);
				continue;
			}
			$matchedKeys++;
			if (
				$bigger->isOptionalKey($i) === $smaller->isOptionalKey($j)
				&& $biggerValueTypes[$i]->equals($smallerValueTypes[$j])
			) {
				continue;
			}
			$differingKeys++;
			$differingMatchedKeys[$i] = $j;
			// a union is not a single value, and asking would visit its members
			if ($hasDifferentValues || $biggerValueTypes[$i] instanceof UnionType || $smallerValueTypes[$j] instanceof UnionType) {
				continue;
			}
			$biggerValueKey = SingleValueUnionRule::getValueKey($biggerValueTypes[$i]);
			$smallerValueKey = $biggerValueKey !== null ? SingleValueUnionRule::getValueKey($smallerValueTypes[$j]) : null;
			$hasDifferentValues = $smallerValueKey !== null && $biggerValueKey !== $smallerValueKey;
		}
		if ($matchedKeys !== count($smallerKeys)) {
			return null;
		}

		if ($differingKeys === 0) {
			if ($bigger->sharesKeyOrderWith($smaller)) {
				return $bigger;
			}
			// the same keys and values in another order, or in an order one does not know: the keys come in any order
			return $bigger->isKeyOrderKnown() ? $smaller->mergeWith($bigger) : $bigger->mergeWith($smaller);
		}

		if ($differingKeys === 1 && $smallerKeys !== []) {
			$merged = $bigger->mergeWith($smaller);
			if (count($biggerValueTypes) === 1 && $merged->getValueTypes()[0] instanceof UnionType) {
				// values told apart only by the order of the keys of arrays in them merge; asked both ways, so that
				// the union does not depend on which shape is the bigger one. Each value is traversed once: the
				// values of nested lists hold each other at every level
				$biggerValue = self::withoutKeyOrder($biggerValueTypes[0]);
				$smallerValue = self::withoutKeyOrder($smallerValueTypes[0]);
				if ($biggerValue->isSuperTypeOf($smallerValue)->and($smallerValue->isSuperTypeOf($biggerValue))->no()) {
					// `array{'a'}|array{'b'}` stays apart: functions that make keys of the
					// values, such as array_fill_keys(), tell the shapes apart by them
					return null;
				}
			}

			return $merged;
		}

		if (self::areListsOfOneLengthRange($bigger, $smaller)) {
			return $bigger->mergeWith($smaller);
		}

		if ($hasDifferentValues) {
			return null;
		}
		// a shape that knows its key order holds one in another order, or one that does not know it, after
		// forgetting its order: `array{a: mixed, b: mixed}` written in code and `array{a: int, b: int}`
		// written in PHPDoc are one unordered shape
		if (!$biggerRequiresOtherKey && self::holdsAtKeys($bigger, $smaller, $differingMatchedKeys)) {
			$merged = self::holdShape($bigger->sharesKeyOrderWith($smaller) || !$bigger->isKeyOrderKnown() ? $bigger : $bigger->forgetKeyOrder(), $smaller);
			if ($merged !== null) {
				return $merged;
			}
		}
		if ($matchedKeys === count($bigger->getKeyTypes()) && self::holdsAtKeys($smaller, $bigger, array_flip($differingMatchedKeys))) {
			return self::holdShape($smaller->sharesKeyOrderWith($bigger) || !$smaller->isKeyOrderKnown() ? $smaller : $smaller->forgetKeyOrder(), $bigger);
		}

		return null;
	}

	/**
	 * Whether the union of the shapes is $holder, which has every key of $held.
	 * isSuperTypeOf() alone does not tell: it lets a shape hold one with more
	 * keys, so at a key holding shapes, `array{}|array{string}` would hold
	 * `array{0: string, 1?: string}` and the union would lose the lists of two.
	 * Merging $held into $holder unions their values at each key exactly.
	 *
	 * Returns the union when $holder holds $held: $holder, or the merged shape
	 * when it differs from $holder only in the witness types of mixed values,
	 * which take no part in what the shapes hold but are kept.
	 */
	private static function holdShape(ConstantArrayType $holder, ConstantArrayType $held): ?ConstantArrayType
	{
		if ($holder->isSuperTypeOf($held)->yes()) {
			$merged = $holder->mergeWith($held);
			if ($merged->equals($holder)) {
				return $holder;
			}
			if (self::withoutWitnessTypes($merged)->equals(self::withoutWitnessTypes($holder))) {
				return $merged;
			}
		}

		return null;
	}

	/**
	 * Whether $holder holds $held at the given keys, by the index in $holder
	 * to that in $held, as holdShape() asks of the whole shapes. At the keys
	 * where the shapes do not differ the values are equal and hold each
	 * other, so asking only the others first turns most pairs of shapes down
	 * without comparing large equal values, such as nested shapes, member by
	 * member.
	 *
	 * @param array<int, int> $keys
	 */
	private static function holdsAtKeys(ConstantArrayType $holder, ConstantArrayType $held, array $keys): bool
	{
		$holderKeyTypes = $holder->getKeyTypes();
		$holderValueTypes = $holder->getValueTypes();
		foreach ($keys as $i => $j) {
			if (!$holder->isOptionalKey($i) && $held->isOptionalKey($j)) {
				return false;
			}
			if (!self::holdsValue($holderValueTypes[$i], $held->getOffsetValueType($holderKeyTypes[$i]))) {
				return false;
			}
		}

		return true;
	}

	/** Whether the union of the values is $holder, see holdShape(). */
	private static function holdsValue(Type $holder, Type $held): bool
	{
		if ($holder->isSuperTypeOf($held)->yes()) {
			// the union as the holder alone, when it knows it, does not go through the rules of
			// TypeCombinator::union(); a shape holding another one is usually such a union
			$union = $holder->tryUnion($held) ?? TypeCombinator::union($holder, $held);

			return $union->equals($holder) || self::withoutWitnessTypes($union)->equals(self::withoutWitnessTypes($holder));
		}

		return false;
	}

	/** The type with the arrays in it, at any depth, not knowing their key order. */
	private static function withoutKeyOrder(Type $type): Type
	{
		return TypeTraverser::map($type, static function (Type $type, callable $traverse): Type {
			// rebuilding a recursive type unions its body, which merges shapes through here again
			if ($type instanceof RecursiveType || $type instanceof RecursiveTypeReference) {
				return $type;
			}
			if ($type instanceof ConstantArrayType && !$type instanceof TemplateType && $type->isKeyOrderKnown()) {
				return $traverse($type->forgetKeyOrder());
			}

			return $traverse($type);
		});
	}

	private static function withoutWitnessTypes(Type $type): Type
	{
		return TypeTraverser::map($type, static function (Type $type, callable $traverse): Type {
			if ($type instanceof MixedType && $type->getWitnessType() !== null) {
				return $type->changeWitnessType(null);
			}

			return $traverse($type);
		});
	}

	/**
	 * The union of two shapes as one shape in a union that holds the empty
	 * array as well: when the merged shape holds the two and at most the empty
	 * array besides, such as `array{a: 1}|array{a?: 1, b: 2}` beside
	 * `array{}`, which together are `array{a?: 1, b?: 2}`.
	 *
	 * The shapes are not empty and not lists - a list holds the lists of its lengths, which
	 * tryUnion() merges - and have the same value at each key
	 * they share, so the shapes they hold are the sets of keys from their
	 * required keys to all their keys, and counting those sets tells whether
	 * the merged shape holds any other.
	 */
	public static function tryUnionBesideEmptyArray(ConstantArrayType $array, ConstantArrayType $otherType): ?ConstantArrayType
	{
		if (
			$array instanceof TemplateType
			|| $otherType instanceof TemplateType
			|| $array->isUnsealed()->yes()
			|| $otherType->isUnsealed()->yes()
			|| $array->isList()->yes()
			|| $otherType->isList()->yes()
			// the empty array itself stays apart, see tryUnion()
			|| $array->getKeyTypes() === []
			|| $otherType->getKeyTypes() === []
		) {
			return null;
		}

		[$bigger, $smaller] = count($array->getKeyTypes()) >= count($otherType->getKeyTypes())
			? [$array, $otherType]
			: [$otherType, $array];
		$biggerKeys = [];
		foreach ($bigger->getKeyTypes() as $i => $keyType) {
			$biggerKeys[$keyType->getValue()] = $i;
		}

		$biggerValueTypes = $bigger->getValueTypes();
		$smallerValueTypes = $smaller->getValueTypes();
		$biggerRequired = count($biggerKeys) - count($bigger->getOptionalKeys());
		$smallerRequired = 0;
		// the keys both require, and the keys either requires
		$bothRequire = 0;
		$eitherRequires = $biggerRequired;
		$biggerRequiredInSmaller = 0;
		foreach ($smaller->getKeyTypes() as $j => $keyType) {
			$i = $biggerKeys[$keyType->getValue()] ?? null;
			if ($i === null || !$biggerValueTypes[$i]->equals($smallerValueTypes[$j])) {
				return null;
			}
			if (!$bigger->isOptionalKey($i)) {
				$biggerRequiredInSmaller++;
			}
			if ($smaller->isOptionalKey($j)) {
				continue;
			}
			$smallerRequired++;
			if ($bigger->isOptionalKey($i)) {
				$eitherRequires++;
			} else {
				$bothRequire++;
			}
		}
		// the sets of keys of the merged shape and those of both, without the empty one
		$biggerCount = count($biggerKeys);
		$smallerCount = count($smaller->getKeyTypes());
		if ($biggerCount - $bothRequire > self::KEY_SETS_COUNTED_LIMIT) {
			return null;
		}
		$merged = (1 << $biggerCount - $bothRequire) - ($bothRequire === 0 ? 1 : 0);
		// the sets of keys both hold: from the keys either requires to the
		// keys of the smaller one, when it has all the keys the bigger requires
		$shared = $biggerRequiredInSmaller === $biggerRequired ? 1 << $smallerCount - $eitherRequires : 0;
		$union = (1 << $biggerCount - $biggerRequired)
			+ (1 << $smallerCount - $smallerRequired)
			- $shared
			- ($biggerRequired === 0 || $smallerRequired === 0 ? 1 : 0);
		if ($merged !== $union) {
			return null;
		}

		return $bigger->mergeWith($smaller);
	}

	/**
	 * Whether two lists are one list of the lengths of both: a list shape holds
	 * the lists of each length from its required keys to all its keys, the
	 * value at each position being its value type there. The merged list,
	 * with the union of the values at each position, holds exactly the two when
	 * at each length it holds, the lists of that length the two hold are one
	 * product of values: one list's, or both when one holds the other's or
	 * they differ at one position below that length only.
	 *
	 * $bigger has every key of $smaller.
	 */
	private static function areListsOfOneLengthRange(ConstantArrayType $bigger, ConstantArrayType $smaller): bool
	{
		if (!$bigger->isList()->yes() || !$smaller->isList()->yes()) {
			return false;
		}

		$biggerMax = count($bigger->getKeyTypes());
		$smallerMax = count($smaller->getKeyTypes());
		$biggerMin = $biggerMax - count($bigger->getOptionalKeys());
		$smallerMin = $smallerMax - count($smaller->getOptionalKeys());
		if ($smallerMax === 0 || $smallerMax < $biggerMin - 1) {
			// the empty array stays apart, see tryUnion(); or a
			// length of neither between them
			return false;
		}

		// a list's keys are its positions in order
		$biggerValueTypes = $bigger->getValueTypes();
		$smallerValueTypes = $smaller->getValueTypes();
		$minLength = min($biggerMin, $smallerMin);
		// the positions below the length where the values differ, and whether
		// one list's values hold the other's at all of them - asked only when
		// a length needs it, for each position at most once in each direction
		$differingPositions = [];
		$biggerHoldsSmaller = true;
		$biggerChecked = 0;
		$smallerHoldsBigger = true;
		$smallerChecked = 0;
		for ($length = 1; $length <= $biggerMax; $length++) {
			$i = $length - 1;
			if ($i < $smallerMax && !$biggerValueTypes[$i]->equals($smallerValueTypes[$i])) {
				$differingPositions[] = $i;
			}
			if ($length < $minLength) {
				continue;
			}

			$inBigger = $length >= $biggerMin;
			$inSmaller = $length >= $smallerMin && $length <= $smallerMax;
			if ($inBigger && $inSmaller) {
				if (
					count($differingPositions) > 1
					&& !self::holdValuesAt($biggerValueTypes, $smallerValueTypes, $differingPositions, $biggerChecked, $biggerHoldsSmaller)
					&& !self::holdValuesAt($smallerValueTypes, $biggerValueTypes, $differingPositions, $smallerChecked, $smallerHoldsBigger)
				) {
					return false;
				}
			} elseif ($inBigger) {
				if (!self::holdValuesAt($biggerValueTypes, $smallerValueTypes, $differingPositions, $biggerChecked, $biggerHoldsSmaller)) {
					return false;
				}
			} elseif (!self::holdValuesAt($smallerValueTypes, $biggerValueTypes, $differingPositions, $smallerChecked, $smallerHoldsBigger)) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the holder's values hold the held ones at each of the positions,
	 * continuing from the $checked positions asked before with the answer $holds.
	 *
	 * @param array<int, Type> $holderValueTypes
	 * @param array<int, Type> $heldValueTypes
	 * @param list<int> $positions
	 */
	private static function holdValuesAt(array $holderValueTypes, array $heldValueTypes, array $positions, int &$checked, bool &$holds): bool
	{
		while ($holds && $checked < count($positions)) {
			$i = $positions[$checked++];
			$holds = self::holdsValue($holderValueTypes[$i], $heldValueTypes[$i]);
		}

		return $holds;
	}

}
