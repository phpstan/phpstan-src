<?php declare(strict_types = 1);

namespace PHPStan\Type\Combinator;

use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\Accessory\NonEmptyArrayType;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantArrayTypeBuilder;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use function array_key_exists;
use function count;
use function in_array;
use function max;

/**
 * The non-empty shapes with different keys fold into one shape, the keys
 * missing from some of them becoming optional - as loop generalization folds
 * them. Which keys go together is lost, but unlike degrading them, every key
 * keeps its own value type.
 *
 * Only shapes that all share a required key, or that one of them holds all the
 * keys of, fold: they are variants of one record, like the record and the parts
 * of it written before it existed. Other shapes, such as lookup maps of disjoint
 * keys, would fold into a shape of all their keys, too big to keep inside the
 * shape enclosing them. And the fold is kept only when it is small enough;
 * otherwise the shapes are left for the next step.
 *
 * A lone shape, too big for the shapes nested in it, keeps its keys too: only
 * its values widen, instead of the whole shape degrading to an oversized array.
 *
 * @internal
 */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/SharedKeyShapeWidening.cpp')]
final class SharedKeyShapeWidening implements WideningStep
{

	public function apply(array $types): array
	{
		if (self::foldsToNoRecord($types)) {
			return $types;
		}

		$merged = null;
		$result = [];
		$largestShapeSize = 0;
		foreach ($types as $type) {
			$shape = ArrayWidening::asShape($type);
			if ($shape === null || !$shape->isIterableAtLeastOnce()->yes()) {
				$result[] = $type;
				continue;
			}
			$largestShapeSize = max($largestShapeSize, count($shape->getKeyTypes()));
			if ($merged === null) {
				$merged = $shape;
				continue;
			}
			$merged = self::fold($merged, $shape);
			if ($merged === null) {
				return $types;
			}
		}
		if ($merged === null) {
			return $types;
		}

		$folded = count($result) + 1 < count($types);
		$merged = ArrayWidening::widenValueTypes($merged);
		if ($folded && count($merged->getOptionalKeys()) >= count($merged->getKeyTypes())) {
			if ($largestShapeSize < count($merged->getKeyTypes())) {
				return $types;
			}

			// every folded shape is non-empty, but no key is in all of them
			$result[] = TypeCombinator::intersect($merged, new NonEmptyArrayType());
		} else {
			$result[] = $merged;
		}
		return ArrayWidening::isWithinLimit($result) ? $result : $types;
	}

	/**
	 * Whether apply() would fold the shapes only to give them up: no key is
	 * required in all of them and none of them holds all the keys. Unless a
	 * shape absorbs the keys of another into its extras, the fold has every
	 * key of the shapes, required only where all of them require it - known
	 * from the keys alone, before the value types at each key are unioned.
	 *
	 * @param list<Type> $types
	 */
	private static function foldsToNoRecord(array $types): bool
	{
		$shapeCount = 0;
		$largestShapeSize = 0;
		$keyCounts = [];
		$requiredCounts = [];
		foreach ($types as $type) {
			$shape = ArrayWidening::asShape($type);
			if ($shape === null || !$shape->isIterableAtLeastOnce()->yes()) {
				continue;
			}
			if ($shape->isUnsealed()->yes()) {
				return false;
			}
			$shapeCount++;
			$largestShapeSize = max($largestShapeSize, count($shape->getKeyTypes()));
			foreach ($shape->getKeyTypes() as $i => $keyType) {
				$key = $keyType->getValue();
				$keyCounts[$key] = ($keyCounts[$key] ?? 0) + 1;
				if ($shape->isOptionalKey($i)) {
					continue;
				}
				$requiredCounts[$key] = ($requiredCounts[$key] ?? 0) + 1;
			}
		}
		if ($shapeCount < 2 || $largestShapeSize >= count($keyCounts)) {
			return false;
		}

		return !in_array($shapeCount, $requiredCounts, true);
	}

	private static function fold(ConstantArrayType $merged, ConstantArrayType $shape): ?ConstantArrayType
	{
		if ($merged->getUnsealedTypes() === null || $shape->getUnsealedTypes() === null) {
			// the legacy merge keeps only the keys of $merged - add the
			// keys only $shape has to it first, as optional keys
			$mergedKeys = [];
			foreach ($merged->getKeyTypes() as $keyType) {
				$mergedKeys[$keyType->getValue()] = true;
			}
			$builder = null;
			foreach ($shape->getKeyTypes() as $i => $keyType) {
				if (array_key_exists($keyType->getValue(), $mergedKeys)) {
					continue;
				}
				$builder ??= ConstantArrayTypeBuilder::createFromConstantArray($merged);
				$builder->setOffsetValueType($keyType, $shape->getValueTypes()[$i], true);
			}
			if ($builder !== null) {
				$extended = ArrayWidening::asShape($builder->getArray());
				if ($extended === null) {
					return null;
				}
				// the keys only $shape has go where $shape lists them
				$merged = $extended->inMergedKeyOrderOf($merged, $shape);
			}
		}

		return $merged->mergeWith($shape);
	}

}
