<?php declare(strict_types = 1);

namespace PHPStan\Type\Php;

use PHPStan\Type\ArrayType;
use PHPStan\Type\MixedType;
use PHPStan\Type\NeverType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function array_pop;

/**
 * The values that are not arrays at any depth of a nested array, and their keys,
 * which is what functions that walk nested arrays like array_walk_recursive()
 * and filter_var() with FILTER_REQUIRE_ARRAY take one by one.
 */
final class NestedArrayLeaves
{

	/**
	 * @return array{Type, Type} the key type and the value type of the leaves
	 */
	public static function get(Type $arrayType): array
	{
		$anyArray = new ArrayType(new MixedType(), new MixedType());
		$keyTypes = [];
		$leafTypes = [];
		$visited = [];
		$pending = [$arrayType];
		while ($pending !== []) {
			$type = array_pop($pending);
			foreach ($visited as $visitedType) {
				if ($visitedType->equals($type)) {
					continue 2;
				}
			}
			$visited[] = $type;

			$valueType = $type->getIterableValueType();
			$keyTypes[] = $type->getIterableKeyType();
			$leafTypes[] = TypeCombinator::remove($valueType, $anyArray);
			$nestedType = TypeCombinator::intersect($valueType, $anyArray);
			if ($nestedType instanceof NeverType) {
				continue;
			}

			$pending[] = $nestedType;
		}

		return [TypeCombinator::union(...$keyTypes), TypeCombinator::union(...$leafTypes)];
	}

}
