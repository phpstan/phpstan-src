<?php declare(strict_types = 1);

namespace PHPStan\Type\Combinator;

use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\TypeKind;
use function array_values;

/**
 * Array shapes too big to keep apart are folded before they merge exactly:
 * shapes with the same keys merge, shapes sharing a required key fold into
 * one, and what is still too big degrades to an oversized array. The arrays
 * keep the accessory types they all have. widen() runs it, union() does not.
 *
 * @internal
 */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/FoldedShapeUnionRule.cpp')]
final class FoldedShapeUnionRule implements UnionRule
{

	public function getKindMask(): int
	{
		return TypeKind::ARRAY;
	}

	public function mergesConstantScalarValues(): bool
	{
		return true;
	}

	public function apply(array $types, array $normalizedGroups): array
	{
		[$arrays, $dropped] = ArrayUnion::getMergeableArrays($types);
		if ($arrays === []) {
			return $types;
		}

		$shapes = [];
		foreach ($arrays as $i => $array) {
			$constantArrays = $array->getConstantArrays();
			// the general arrays are bounded by GeneralArrayUnionRule
			if ($constantArrays === []) {
				unset($arrays[$i]);
				continue;
			}
			if (!$array->isConstantArray()->yes()) {
				$shapes[] = $array;
				continue;
			}
			foreach ($constantArrays as $constantArray) {
				$shapes[] = $constantArray;
			}
		}

		if ($shapes === []) {
			return $types;
		}

		$allNonEmpty = true;
		foreach ($arrays as $array) {
			if ($array->isIterableAtLeastOnce()->yes()) {
				continue;
			}
			$allNonEmpty = false;
			break;
		}
		$accessoryTypes = ArrayUnion::getCommonAccessoryTypes(array_values($arrays));
		$result = [];
		foreach (ArrayUnion::reduceShapes(ArrayWidening::widen($shapes)) as $shape) {
			if ($allNonEmpty && $shape->isIterableAtLeastOnce()->no()) {
				continue;
			}
			$result[] = ArrayUnion::withAccessoryTypes($shape, $accessoryTypes);
		}

		return ArrayUnion::replaceArrayMembers($types, $arrays + $dropped, $result);
	}

}
