<?php declare(strict_types = 1);

namespace PHPStan\Type\Combinator;

use PHPStan\Turbo\ShadowedByTurboExtension;
use PHPStan\Type\Accessory\AccessoryArrayListType;
use PHPStan\Type\Accessory\NonEmptyArrayType;
use PHPStan\Type\Accessory\OversizedArrayType;
use PHPStan\Type\ArrayType;
use PHPStan\Type\BenevolentUnionType;
use PHPStan\Type\Constant\ConstantArrayType;
use PHPStan\Type\Constant\ConstantArrayTypeBuilder;
use PHPStan\Type\ConstantScalarType;
use PHPStan\Type\GeneralizePrecision;
use PHPStan\Type\Generic\TemplateType;
use PHPStan\Type\IntersectionType;
use PHPStan\Type\Type;
use PHPStan\Type\TypeCombinator;
use PHPStan\Type\TypeTraverser;
use PHPStan\Type\UnionType;
use PHPStan\Type\VerbosityLevel;
use function array_values;
use function count;

/**
 * The last step: every non-empty shape degrades to an oversized general array
 * of its generalized keys and values, and when every array degraded, they
 * merge into one. Empty shapes stay as they are - with the oversized
 * accessory, they would be a contradictory `array{}&oversized-array`. Shapes
 * whose keys are all optional can be empty too, so they degrade to the union
 * of `array{}` and their oversized non-empty part.
 *
 * The constant scalar keys and values generalize only when the types hold more
 * values than ConstantArrayTypeBuilder::ARRAY_COUNT_LIMIT. Shapes that degrade
 * for their number alone, over ArrayWidening::UNION_SHAPES_LIMIT, hold few
 * values and keep them and their keys: a list appended to in many branches
 * still knows its values, and a map still knows its keys.
 *
 * @internal
 */
#[ShadowedByTurboExtension(implementation: __DIR__ . '/../../../turbo-ext/src/OversizedArrayWidening.cpp')]
final class OversizedArrayWidening implements WideningStep
{

	public function apply(array $types): array
	{
		$keepConstants = TypeCombinator::countConstantArrayValueTypes($types) <= ConstantArrayTypeBuilder::ARRAY_COUNT_LIMIT;
		$results = [];
		$emptyArrays = [];
		$eachIsOversized = true;
		foreach ($types as $type) {
			if ($type->isConstantArray()->yes() && $type->isIterableAtLeastOnce()->no()) {
				$emptyArrays[] = $type;
				continue;
			}

			$isOversized = false;
			$result = TypeTraverser::map($type, static function (Type $type, callable $traverse) use (&$isOversized, $keepConstants): Type {
				if (!$type instanceof ConstantArrayType) {
					return $traverse($type);
				}

				if ($type->isIterableAtLeastOnce()->no()) {
					return $type;
				}

				$isOversized = true;

				return self::degrade($type, $keepConstants);
			});

			if (!$isOversized) {
				$eachIsOversized = false;
			}

			if ($isOversized && $result instanceof UnionType && !$result instanceof TemplateType && !$result instanceof BenevolentUnionType) {
				foreach ($result->getTypes() as $member) {
					$results[] = $member;
				}
				continue;
			}

			$results[] = $result;
		}

		if (!$eachIsOversized || $results === []) {
			return [...$emptyArrays, ...$results];
		}

		// a value type holding shapes, such as `int|array{a: int}`, merges
		// its arrays only, and the rest of it stays beside them
		$arrays = [];
		$otherTypes = [];
		$emptyMembers = [];
		$hasPlainEmpty = false;
		foreach ($results as $result) {
			$members = $result instanceof UnionType && !$result instanceof TemplateType ? $result->getTypes() : [$result];
			foreach ($members as $member) {
				if (!$member->isArray()->yes()) {
					$otherTypes[] = $member;
				} elseif ($member->isConstantArray()->yes() && $member->isIterableAtLeastOnce()->no()) {
					if (ArrayWidening::asShape($member) !== null) {
						if (!$hasPlainEmpty) {
							$emptyMembers[] = $member;
							$hasPlainEmpty = true;
						}
					} else {
						$emptyMembers[] = $member;
					}
				} else {
					$arrays[] = $member;
				}
			}
		}
		if ($arrays === []) {
			return [...$emptyArrays, ...$results];
		}

		$eachIsList = true;
		$canBeEmpty = false;
		$keyTypes = [];
		$valueTypes = [];
		foreach ($arrays as $array) {
			$keyTypes[] = $array->getIterableKeyType();
			$valueTypes[] = $array->getIterableValueType();
			if (!$array->isIterableAtLeastOnce()->yes()) {
				$canBeEmpty = true;
			}
			if ($array->isList()->yes()) {
				continue;
			}
			$eachIsList = false;
		}
		if ($canBeEmpty && !$hasPlainEmpty) {
			$emptyMembers[] = new ConstantArrayType([], []);
		}

		$keyType = TypeCombinator::union(...$keyTypes);
		$valueType = TypeCombinator::widen(TypeCombinator::union(...$valueTypes));

		if ($valueType instanceof UnionType && count($valueType->getTypes()) > ConstantArrayTypeBuilder::ARRAY_COUNT_LIMIT) {
			$valueType = $valueType->generalize(GeneralizePrecision::lessSpecific());
		}

		return [...$emptyArrays, ...$emptyMembers, ...$otherTypes, self::oversizedArray($keyType, $valueType, $eachIsList)];
	}

	private static function degrade(ConstantArrayType $type, bool $keepConstants): Type
	{
		$isList = $type->isList()->yes();
		$valueTypes = [];
		$keyTypes = [];
		$innerValueTypes = $type->getValueTypes();
		foreach ($type->getKeyTypes() as $i => $innerKeyType) {
			$generalizedKeyType = $keepConstants ? $innerKeyType : $innerKeyType->generalize(GeneralizePrecision::moreSpecific());
			$keyTypes[$generalizedKeyType->describe(VerbosityLevel::precise())] = $generalizedKeyType;

			// Inner traversal of the value position. Two subtleties, both
			// of which produced types that failed to be super-types of
			// their contributors:
			// - Empty constant arrays must be left alone; wrapping them
			//   builds a contradictory `array{}&oversized-array`.
			// - Fall through via `$innerTraverse`, not the outer
			//   traversal. The outer callback fully generalizes a
			//   sealed `ConstantArrayType` into `array<intKey, V>&...`,
			//   which is correct at the top level but wrong inside a
			//   value position: it would treat a sealed `array{a: 1}`
			//   reached via `array{}|array{a: 1}` differently from one
			//   reached directly, leaving the union with a mix of shapes
			//   it cannot unify cleanly.
			$generalizedValueType = TypeTraverser::map($innerValueTypes[$i], static function (Type $type, callable $innerTraverse) use ($keepConstants): Type {
				if ($type instanceof ConstantArrayType && $type->isIterableAtLeastOnce()->no()) {
					return $type;
				}

				if ($type instanceof ArrayType || $type instanceof ConstantArrayType) {
					return new IntersectionType([$type, new OversizedArrayType()]);
				}

				if ($type instanceof ConstantScalarType) {
					return $keepConstants ? $type : $type->generalize(GeneralizePrecision::moreSpecific());
				}

				return $innerTraverse($type);
			});
			$valueTypes[$generalizedValueType->describe(VerbosityLevel::precise())] = $generalizedValueType;
		}

		$oversized = self::oversizedArray(
			TypeCombinator::union(...array_values($keyTypes)),
			TypeCombinator::widen(TypeCombinator::union(...array_values($valueTypes))),
			$isList,
		);

		if (!$type->isIterableAtLeastOnce()->yes()) {
			return TypeCombinator::union(new ConstantArrayType([], []), $oversized);
		}

		return $oversized;
	}

	private static function oversizedArray(Type $keyType, Type $valueType, bool $isList): Type
	{
		$accessories = [];
		if ($isList) {
			$accessories[] = new AccessoryArrayListType();
		}
		$accessories[] = new NonEmptyArrayType();
		$accessories[] = new OversizedArrayType();

		return TypeCombinator::intersect(new ArrayType($keyType, $valueType), ...$accessories);
	}

}
